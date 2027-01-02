<?php

declare(strict_types=1);

namespace SpecShaper\GdprBundle\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use SpecShaper\EncryptBundle\Encryptors\AesCbcEncryptor;
use SpecShaper\EncryptBundle\Encryptors\AesGcmEncryptor;
use SpecShaper\EncryptBundle\Encryptors\EncryptorFactory;
use SpecShaper\EncryptBundle\Encryptors\EncryptorInterface;
use SpecShaper\GdprBundle\Model\PersonalData;
use SpecShaper\GdprBundle\Types\PersonalDataType;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Repairs stored plaintext and rotates personal data to a different key.
 *
 * Uses Doctrine DBAL to read the original stored values and preserve the rest of each PersonalData object.
 * Applies changes to the selected fields in a single transaction.
 */
final class ReencryptDataCommand extends Command
{
    private const BATCH_SIZE = 250;
    private const ENCRYPTED_SUFFIX = '<ENC>';

    public function __construct(
        private ManagerRegistry $doctrine,
        private EncryptorInterface $encryptor,
        private bool $encryptionDisabled,
        private ?string $defaultAssociatedData = null
    ) {
        parent::__construct('gdpr:reencrypt');
    }

    protected function configure(): void
    {
        $this->setDescription('Encrypt stored personal data or rotate it to a new key')
            ->addArgument('entity', InputArgument::OPTIONAL, 'Mapped entity class')
            ->addArgument('field', InputArgument::OPTIONAL, 'Mapped personal data field, including dotted paths')
            ->addOption('em', null, InputOption::VALUE_REQUIRED, 'Doctrine entity manager name')
            ->addOption('new-key-file', null, InputOption::VALUE_REQUIRED, 'File holding the new base64 encryption key')
            ->addOption('previous-key-file', null, InputOption::VALUE_REQUIRED, 'File holding the previous base64 encryption key')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate and count changes without writing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->encryptionDisabled) {
            $output->writeln('<error>Enable the configured encryptor before running this command.</error>');

            return self::FAILURE;
        }

        try {
            $em = $this->doctrine->getManager($input->getOption('em'));
            if (!$em instanceof EntityManagerInterface) {
                throw new \InvalidArgumentException('Select a Doctrine ORM entity manager.');
            }
            $newKeyFile = $input->getOption('new-key-file');
            $previousKeyFile = $input->getOption('previous-key-file');
            if ($newKeyFile !== null && $previousKeyFile !== null) {
                throw new \InvalidArgumentException('Provide either the new key file or the previous key file.');
            }
            $source = $previousKeyFile === null ? $this->encryptor : $this->createEncryptor($previousKeyFile);
            $destination = $newKeyFile === null ? $this->encryptor : $this->createEncryptor($newKeyFile);
            if ($source !== $destination) {
                $this->checkKeys($source, $destination);
            }
            $targets = $this->getTargets($em, $input->getArgument('entity'), $input->getArgument('field'), $source !== $destination);
        } catch (\InvalidArgumentException $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return self::INVALID;
        } catch (\Throwable) {
            $output->writeln('<error>Could not initialize Doctrine metadata or the encryptors.</error>');

            return self::FAILURE;
        }

        $connection = $em->getConnection();
        $dryRun = $input->getOption('dry-run');
        $changed = 0;
        $flagsRepaired = 0;
        $targetLabel = 'the transaction';
        $previousIsolation = null;

        try {
            // Keep the batch reads and writes consistent while other database sessions are active.
            if (!$dryRun && $connection->getTransactionIsolation() !== TransactionIsolationLevel::SERIALIZABLE) {
                $previousIsolation = $connection->getTransactionIsolation();
                $connection->setTransactionIsolation(TransactionIsolationLevel::SERIALIZABLE);
            }

            $connection->transactional(function () use (
                $connection, $targets, $source, $destination, $dryRun, &$targetLabel, &$changed, &$flagsRepaired
            ): void {
                foreach ($targets as [$metadata, $field, $discriminators]) {
                    $targetLabel = $metadata->getName().'::'.$field;
                    [$fieldChanged, $fieldFlagsRepaired] = $this->processField(
                        $connection, $metadata, $field, $discriminators, $source, $destination, $dryRun
                    );
                    $changed += $fieldChanged;
                    $flagsRepaired += $fieldFlagsRepaired;
                }
            });
        } catch (\Throwable) {
            $output->writeln(sprintf(
                '<error>The transaction failed while processing %s. Check the configured keys and stored values before retrying.</error>',
                $targetLabel
            ));

            return self::FAILURE;
        } finally {
            if ($previousIsolation !== null) {
                $connection->setTransactionIsolation($previousIsolation);
            }
        }

        $output->writeln(sprintf($dryRun ? 'Would encrypt %d value(s).' : 'Encrypted %d value(s).', $changed));
        if ($flagsRepaired > 0) {
            $output->writeln(sprintf($dryRun ? 'Would repair %d encryption flag(s).' : 'Repaired %d encryption flag(s).', $flagsRepaired));
        }

        return self::SUCCESS;
    }

    /**
     * Resolve the physical fields to process. During rotation, include fields that may still hold ciphertext.
     *
     * @return list<array{ClassMetadata, string, list<int|string>}> Entity metadata, field name, and discriminator values
     */
    private function getTargets(EntityManagerInterface $em, ?string $entity, ?string $field, bool $rotating): array
    {
        $metadataFactory = $em->getMetadataFactory();
        if ($entity !== null && $metadataFactory->isTransient($entity)) {
            throw new \InvalidArgumentException('The requested entity is not mapped by this entity manager.');
        }

        $classes = $entity === null ? $metadataFactory->getAllMetadata() : [$em->getClassMetadata($entity)];
        $targets = [];

        foreach ($classes as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass) {
                continue;
            }

            foreach ($metadata->fieldMappings as $name => $mapping) {
                $encryption = $mapping['options']['isEncrypted'] ?? null;
                if (($field !== null && $name !== $field)
                    || $mapping['type'] !== PersonalDataType::NAME
                    || (!$rotating && $encryption === false)
                ) {
                    continue;
                }

                if ($metadata->isInheritedField($name)) {
                    if ($entity === null) {
                        // The declaring entity covers the same column during a full scan.
                        continue;
                    }
                    if ($metadata->isInheritanceTypeJoined()) {
                        throw new \InvalidArgumentException('Select the entity that declares the encrypted field in the joined hierarchy.');
                    }
                }

                $discriminators = [];
                if ($metadata->isInheritanceTypeSingleTable() && $metadata->getName() !== $metadata->rootEntityName) {
                    foreach ($metadata->discriminatorMap as $value => $class) {
                        if (is_a($class, $metadata->getName(), true)) {
                            $discriminators[] = $value;
                        }
                    }
                    if ($discriminators === []) {
                        continue;
                    }
                }

                $targets[] = [$metadata, $name, $discriminators];
            }
        }

        if ($targets === []) {
            throw new \InvalidArgumentException('No matching personal data fields are eligible for this operation.');
        }

        return $targets;
    }

    /**
     * Build an encryptor for the file-supplied key independently of application key-loading listeners.
     */
    private function createEncryptor(string $keyFile): EncryptorInterface
    {
        $contents = is_file($keyFile) ? @file_get_contents($keyFile) : false;
        $key = $contents === false ? '' : trim($contents);
        $decodedKey = base64_decode($key, true);
        if ($decodedKey === false || strlen($decodedKey) !== 32) {
            throw new \InvalidArgumentException('Provide a readable file containing a base64-encoded 256-bit key.');
        }

        return (new EncryptorFactory(new EventDispatcher()))
            ->createService($key, $this->defaultAssociatedData, $this->encryptor::class);
    }

    /**
     * Test both encryptors with a synthetic value and reject a rotation that uses the same key on both sides.
     */
    private function checkKeys(EncryptorInterface $source, EncryptorInterface $destination): void
    {
        $probe = bin2hex(random_bytes(16));
        $this->encryptValue($source, $probe);
        $encrypted = $this->encryptValue($destination, $probe);

        try {
            $sameKey = $source->decrypt($encrypted, $this->defaultAssociatedData) === $probe;
        } catch (\Exception) {
            $sameKey = false;
        }
        if ($sameKey) {
            throw new \InvalidArgumentException('The source and destination keys match.');
        }
    }

    /**
     * Process one mapped field in primary-key order and check the original stored value before updating each row.
     *
     * @param list<int|string> $discriminators Discriminator values for the selected class and its subclasses
     *
     * @return array{int, int} Number of values encrypted and number of flags repaired, including dry runs
     */
    private function processField(
        Connection $connection,
        ClassMetadata $metadata,
        string $field,
        array $discriminators,
        EncryptorInterface $source,
        EncryptorInterface $destination,
        bool $dryRun
    ): array {
        $platform = $connection->getDatabasePlatform();
        $table = $platform->quoteSingleIdentifier($metadata->getTableName());
        if ($metadata->getSchemaName() !== null) {
            $table = $platform->quoteSingleIdentifier($metadata->getSchemaName()).'.'.$table;
        }

        $column = $platform->quoteSingleIdentifier($metadata->getColumnName($field));
        $keys = array_map([$platform, 'quoteSingleIdentifier'], $metadata->getIdentifierColumnNames());
        $criteria = [$column.' IS NOT NULL'];
        if ($discriminators !== []) {
            $criteria[] = $platform->quoteSingleIdentifier($metadata->discriminatorColumn['name'])
                .' IN ('.implode(', ', array_fill(0, count($discriminators), '?')).')';
        }
        $select = 'SELECT '.implode(', ', [...$keys, $column]).' FROM '.$table.' WHERE '.implode(' AND ', $criteria);
        $update = 'UPDATE '.$table.' SET '.$column.' = ? WHERE '
            .implode(' AND ', array_map(static fn (string $key) => $key.' = ?', $keys))
            .' AND '.$column.' = ?';

        $type = new PersonalDataType();
        $mappingPolicy = $metadata->getFieldMapping($field)['options']['isEncrypted'] ?? null;
        $lastKey = [];
        $changed = 0;
        $flagsRepaired = 0;

        do {
            [$afterLastKey, $keyParameters] = $this->afterKey($keys, $lastKey);
            $query = $platform->modifyLimitQuery($select.$afterLastKey.' ORDER BY '.implode(', ', $keys), self::BATCH_SIZE);
            $rows = $connection->fetchAllNumeric($query, [...$discriminators, ...$keyParameters]);

            foreach ($rows as $row) {
                $stored = array_pop($row);
                $lastKey = $row;
                if (is_resource($stored)) {
                    $stored = stream_get_contents($stored);
                }

                $data = $type->convertToPHPValue($stored, $platform);
                if (!$data instanceof PersonalData) {
                    throw new \UnexpectedValueException('Invalid stored PersonalData object.');
                }

                $storedFlag = $data->isEncrypted ?? false;
                $value = $data->getData();
                $plain = $this->plaintextToEncrypt($value, $mappingPolicy ?? $storedFlag, $source, $destination);
                if ($plain === null) {
                    if ($mappingPolicy !== true || $storedFlag || $value === null
                        || $value === self::ENCRYPTED_SUFFIX || !str_ends_with($value, self::ENCRYPTED_SUFFIX)
                    ) {
                        continue;
                    }

                    // Rotation already checked ciphertext that uses the destination key.
                    if ($source === $destination) {
                        $this->decryptValue($source, $value);
                    }
                    ++$flagsRepaired;
                } else {
                    $data->setData($this->encryptValue($destination, $plain));
                    ++$changed;
                }

                if ($mappingPolicy !== null) {
                    $data->setIsEncrypted($mappingPolicy);
                }
                if (!$dryRun && (int) $connection->executeStatement(
                    $update,
                    [$type->convertToDatabaseValue($data, $platform), ...$lastKey, $stored]
                ) !== 1) {
                    throw new \RuntimeException('The stored value changed during the command.');
                }
            }
        } while (count($rows) === self::BATCH_SIZE);

        return [$changed, $flagsRepaired];
    }

    /**
     * Build the next batch predicate using the full primary key, including composite keys.
     *
     * @param list<string> $keys Quoted primary key columns
     * @param list<mixed> $lastKey Values of those columns in the last row of the previous batch
     *
     * @return array{string, list<mixed>} SQL predicate and bound values
     */
    private function afterKey(array $keys, array $lastKey): array
    {
        if ($lastKey === []) {
            return ['', []];
        }

        $conditions = [];
        $parameters = [];
        $prefix = [];

        foreach ($keys as $index => $key) {
            $conditions[] = '('.implode(' AND ', [...$prefix, $key.' > ?']).')';
            $prefix[] = $key.' = ?';
            array_push($parameters, ...array_slice($lastKey, 0, $index + 1));
        }

        return [' AND ('.implode(' OR ', $conditions).')', $parameters];
    }

    /**
     * Return the plaintext to repair or rotate, or null when the stored value should be kept as is.
     */
    private function plaintextToEncrypt(
        ?string $stored,
        bool $requiresEncryption,
        EncryptorInterface $source,
        EncryptorInterface $destination
    ): ?string {
        if ($stored === null || !str_ends_with($stored, self::ENCRYPTED_SUFFIX)) {
            return $requiresEncryption ? $stored : null;
        }

        if ($destination === $source) {
            return null;
        }

        if ($stored === self::ENCRYPTED_SUFFIX) {
            throw new \UnexpectedValueException('The ciphertext payload is missing.');
        }

        // AES-GCM can authenticate ciphertext that already uses the destination key.
        if ($destination instanceof AesGcmEncryptor) {
            try {
                if ($destination->decrypt($stored, $this->defaultAssociatedData) !== null) {
                    return null;
                }
            } catch (\Exception) {
                // Try the configured source key.
            }
        }

        return $this->decryptValue($source, $stored);
    }

    private function decryptValue(EncryptorInterface $encryptor, string $stored): string
    {
        $plain = $encryptor->decrypt($stored, $this->defaultAssociatedData);
        // The legacy AES-CBC encryptor can return an empty string on both successful and failed decryption.
        if ($plain === null || $plain === $stored || ($plain === '' && $encryptor instanceof AesCbcEncryptor)) {
            throw new \UnexpectedValueException('The source encryptor could not verify a plaintext value.');
        }

        return $plain;
    }

    /**
     * Encrypt a value and verify that the same encryptor can read it back.
     */
    private function encryptValue(EncryptorInterface $encryptor, string $value): string
    {
        $encrypted = $encryptor->encrypt($value, $this->defaultAssociatedData);
        if ($encrypted === null || !str_ends_with($encrypted, self::ENCRYPTED_SUFFIX)
            || $encryptor->decrypt($encrypted, $this->defaultAssociatedData) !== $value
        ) {
            throw new \UnexpectedValueException('The value could not be encrypted and read back.');
        }

        return $encrypted;
    }
}
