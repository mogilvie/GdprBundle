<?php

namespace SpecShaper\GdprBundle\Subscribers;

use Doctrine\Common\Annotations\Reader;
use Doctrine\Common\EventSubscriber;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Column;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Doctrine\Persistence\Proxy;
use SpecShaper\EncryptBundle\Encryptors\EncryptorInterface;
use SpecShaper\GdprBundle\Model\PersonalData;
use SpecShaper\GdprBundle\Types\PersonalDataType;
use SpecShaper\GdprBundle\Utils\ValueExtractor;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Applies the mapped encryption policy to database writes and exposes plaintext on managed entities.
 */
class GdprSubscriber implements EventSubscriber
{
    public const ENCRYPTOR_INTERFACE_NS = EncryptorInterface::class;

    /**
     * Stored and plaintext values from the last load or successful flush, keyed by entity and field.
     *
     * @var \WeakMap<object, array<string, array{stored: ?string, plain: ?string, data: PersonalData}>>
     */
    private \WeakMap $loadedValues;

    /**
     * Doctrine options for each personal data field, keyed by entity class and field.
     *
     * @var array<class-string, array<string, array<string, mixed>>>
     */
    protected array $personalDataFieldCache = [];

    /**
     * Managed and database copies of each field to reconcile after the flush, grouped by entity manager.
     *
     * @var \WeakMap<EntityManagerInterface, list<array{object, ClassMetadata, string, ?PersonalData, ?PersonalData}>>
     */
    private \WeakMap $pendingWrites;
    private ValueExtractor $valueExtractor;
    private bool $isDisabled;

    public function __construct(
        protected ?Reader $annReader,
        protected EncryptorInterface $encryptor,
        protected EventDispatcherInterface $dispatcher,
        bool $isDisabled
    ) {
        $this->isDisabled = $isDisabled;
        $this->valueExtractor = new ValueExtractor();
        $this->loadedValues = new \WeakMap();
        $this->pendingWrites = new \WeakMap();
    }

    public function getEncryptor(): EncryptorInterface
    {
        return $this->encryptor;
    }

    /**
     * Disable or enable encryption of new values during flush. Existing ciphertext is still decrypted on load.
     */
    public function setIsDisabled(?bool $isDisabled = true): GdprSubscriber
    {
        $this->isDisabled = $isDisabled;

        return $this;
    }

    /**
     * @return list<string> Doctrine lifecycle events handled by this subscriber
     */
    public function getSubscribedEvents(): array
    {
        return [Events::postLoad, Events::onFlush, Events::postFlush];
    }

    /**
     * Prepare personal data in the change sets for scheduled inserts and updates.
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $unitOfWork = $em->getUnitOfWork();
        $writes = [];
        unset($this->pendingWrites[$em]);

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            $this->prepareEntity($em, $entity, true, $writes);
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $this->prepareEntity($em, $entity, false, $writes);
        }

        $this->pendingWrites[$em] = $writes;
    }

    /**
     * Apply the mapped encryption setting, falling back to the object's flag.
     *
     * Reuse stored ciphertext when the value is unchanged. Encrypt existing plaintext if the entity
     * is scheduled for update and the field requires encryption. The form transformer returns a
     * clone for changed values so Doctrine can schedule an update.
     *
     * @param list<array{object, ClassMetadata, string, ?PersonalData, ?PersonalData}> $writes
     */
    private function prepareEntity(EntityManagerInterface $em, object $entity, bool $insert, array &$writes): void
    {
        $metadata = $this->getMetadata($em, $entity);
        $unitOfWork = $em->getUnitOfWork();
        $changes = &$unitOfWork->getEntityChangeSet($entity);
        $loaded = $this->loadedValues[$entity] ?? [];

        foreach ($this->getPersonalDataFields($metadata) as $field => $options) {
            $mapping = $metadata->getFieldMapping($field);
            if (isset($mapping[$insert ? 'notInsertable' : 'notUpdatable'])) {
                continue;
            }

            $value = $metadata->getFieldValue($entity, $field);
            if ($value === null) {
                if (array_key_exists($field, $changes)) {
                    $writes[] = [$entity, $metadata, $field, null, null];
                }

                continue;
            }

            $previous = $loaded[$field] ?? null;
            $data = $value;
            if (!$data instanceof PersonalData) {
                $data = $previous === null
                    ? (new PersonalData())->setCreatedOn(new \DateTime())
                    : clone $previous['data'];
                $data->setData($value);
            }

            $isEncrypted = $options['isEncrypted'] ?? $data->isEncrypted ?? false;
            $plain = $data->getData();
            $sameValue = $previous !== null && $plain === $previous['plain'];
            $fieldChanged = array_key_exists($field, $changes);
            $mustEncrypt = !$this->isDisabled && $isEncrypted && $plain !== null;
            $reuseCiphertext = $sameValue && $previous['stored'] !== $plain;

            if (!$insert && !$fieldChanged && $sameValue && (!$mustEncrypt || $reuseCiphertext)) {
                continue;
            }

            if ($reuseCiphertext) {
                $stored = $previous['stored'];
            } else {
                $stored = $mustEncrypt ? $this->encryptor->encrypt($plain, null) : $plain;
            }

            if ($mustEncrypt && ($stored === null || $stored === $plain)) {
                throw new \UnexpectedValueException('The encryptor did not produce ciphertext for personal data.');
            }

            // Give ciphertext to Doctrine through the change set so managed objects stay readable if the flush fails.
            $forDatabase = clone $data;
            $forDatabase->setData($stored)->setIsEncrypted($isEncrypted);
            if ($mustEncrypt && !$reuseCiphertext && $stored !== $plain) {
                $forDatabase->setUpdatedOn(new \DateTime());
            }
            $changes[$field] = [array_key_exists($field, $changes) ? $changes[$field][0] : $value, $forDatabase];
            $writes[] = [$entity, $metadata, $field, $data, $forDatabase];
        }
    }

    /**
     * Apply the persisted encryption flag and update time to managed objects after a successful flush.
     *
     * Synchronize Doctrine's original values with the plaintext objects.
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $writes = $this->pendingWrites[$em] ?? [];
        unset($this->pendingWrites[$em]);

        foreach ($writes as [$entity, $metadata, $field, $data, $forDatabase]) {
            $metadata->setFieldValue($entity, $field, $data);
            $em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($entity), $field, $data);
            $loaded = $this->loadedValues[$entity] ?? [];
            if ($data === null) {
                unset($loaded[$field]);
            } else {
                $data->setIsEncrypted($forDatabase->isEncrypted);
                if (isset($forDatabase->updatedOn)) {
                    $data->setUpdatedOn($forDatabase->updatedOn);
                }
                $loaded[$field] = ['stored' => $forDatabase->getData(), 'plain' => $data->getData(), 'data' => $data];
            }
            $this->loadedValues[$entity] = $loaded;
        }
    }

    /**
     * Decrypt loaded personal data, apply Doctrine field options, and keep the stored values for later comparison.
     */
    public function postLoad(LifecycleEventArgs $args): void
    {
        $entity = $args->getObject();
        $em = $args->getObjectManager();
        $metadata = $this->getMetadata($em, $entity);
        $loaded = [];

        foreach ($this->getPersonalDataFields($metadata) as $field => $options) {
            $data = $metadata->getFieldValue($entity, $field);
            if (!$data instanceof PersonalData) {
                continue;
            }

            $stored = $data->getData();
            $plain = $this->encryptor->decrypt($stored, null);
            $data->setData($plain);

            foreach ($options as $name => $value) {
                $this->valueExtractor->setValue($data, $name, $value);
            }

            $loaded[$field] = ['stored' => $stored, 'plain' => $plain, 'data' => $data];
            $em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($entity), $field, $data);
        }

        if ($loaded !== []) {
            $this->loadedValues[$entity] = $loaded;
        }
    }

    private function getMetadata(EntityManagerInterface $em, object $entity): ClassMetadata
    {
        return $em->getClassMetadata($entity instanceof Proxy ? get_parent_class($entity) : $entity::class);
    }

    /**
     * @return array<string, array<string, mixed>> Doctrine options keyed by mapped field name, including embedded paths
     */
    private function getPersonalDataFields(ClassMetadata $metadata): array
    {
        if (!isset($this->personalDataFieldCache[$metadata->getName()])) {
            $fields = [];
            foreach ($metadata->fieldMappings as $field => $mapping) {
                if ($mapping['type'] === PersonalDataType::NAME) {
                    $fields[$field] = $mapping['options'] ?? [];
                }
            }
            $this->personalDataFieldCache[$metadata->getName()] = $fields;
        }

        return $this->personalDataFieldCache[$metadata->getName()];
    }

    /**
     * Apply mapped field options to a personal data object.
     *
     * Use cached Doctrine metadata when available and fall back to the column annotation.
     *
     * @return bool Whether the object changed
     */
    public function updateFromAnnotations(string $entityClassName, string $field, PersonalData $personalData): bool
    {
        $options = $this->personalDataFieldCache[$entityClassName][$field] ?? null;
        if ($options === null) {
            $column = $this->annReader?->getPropertyAnnotation(new \ReflectionProperty($entityClassName, $field), Column::class);
            $options = $column->options ?? [];
        }

        $original = clone $personalData;
        foreach ($options as $name => $value) {
            $this->valueExtractor->setValue($personalData, $name, $value);
        }

        return $personalData != $original;
    }
}
