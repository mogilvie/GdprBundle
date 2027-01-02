<?php

declare(strict_types=1);

namespace SpecShaper\GdprBundle\tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\ORMSetup;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use SpecShaper\EncryptBundle\Encryptors\AesCbcEncryptor;
use SpecShaper\EncryptBundle\Encryptors\AesGcmEncryptor;
use SpecShaper\EncryptBundle\Encryptors\EncryptorFactory;
use SpecShaper\EncryptBundle\Encryptors\EncryptorInterface;
use SpecShaper\GdprBundle\Command\ReencryptDataCommand;
use SpecShaper\GdprBundle\Model\PersonalData;
use SpecShaper\GdprBundle\Subscribers\GdprSubscriber;
use SpecShaper\GdprBundle\Types\PersonalDataType;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class PersonalDataEncryptionTest extends TestCase
{
    private EntityManager $em;
    private const EMAIL = 'fixture@example.invalid';

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('The integration test requires pdo_sqlite.');
        }

        if (!Type::hasType(PersonalDataType::NAME)) {
            Type::addType(PersonalDataType::NAME, PersonalDataType::class);
        }

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE gdpr_fixture (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT, preferences_email TEXT, public_name TEXT, revision INTEGER NOT NULL
        )');
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__], true);
        if (method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }

        $this->em = new EntityManager($connection, $configuration);
    }

    public function testMappingEncryptsAnInsertAndAnUpdate(): void
    {
        $encryptor = $this->makeEncryptor($this->makeKey());
        $subscriber = new GdprSubscriber(null, $encryptor, new EventDispatcher(), false);
        $this->em->getEventManager()->addEventSubscriber($subscriber);
        $this->em->getEventManager()->addEventListener(['preUpdate'], new class {
            public function preUpdate(): void
            {
            }
        });

        $record = new EncryptionFixture();
        $record->email = (new PersonalData())->setData(self::EMAIL);
        $record->publicName = (new PersonalData())->setData('fixture')->setIsEncrypted(true);
        $record->preferences->email = (new PersonalData())->setData(self::EMAIL);
        $this->em->persist($record);
        $this->em->flush();

        $original = $this->readData($record->id);
        self::assertNotSame(self::EMAIL, $original->getData());
        self::assertSame(self::EMAIL, $encryptor->decrypt($original->getData(), ''));
        self::assertSame(self::EMAIL, $encryptor->decrypt($this->readData($record->id, 'preferences_email')->getData(), ''));
        self::assertSame(self::EMAIL, $record->preferences->email->getData());
        self::assertSame(self::EMAIL, $record->email->getData());
        self::assertSame('fixture', $this->readData($record->id, 'public_name')->getData());

        ++$record->revision;
        $this->em->flush();
        self::assertSame($original->getData(), $this->readData($record->id)->getData());

        $this->em->clear();
        $record = $this->em->find(EncryptionFixture::class, $record->id);
        $record->email = (new PersonalData())->setData('updated@example.invalid');
        $this->em->flush();
        self::assertSame('updated@example.invalid', $encryptor->decrypt($this->readData($record->id)->getData(), ''));

        $subscriber->setIsDisabled();
        $record->email = (new PersonalData())->setData('disabled@example.invalid');
        $this->em->flush();
        self::assertSame('disabled@example.invalid', $this->readData($record->id)->getData());
    }

    public function testFlushEncryptsMultipleNewEntitiesBeforeTheirIdsAreAssigned(): void
    {
        $encryptor = $this->makeEncryptor($this->makeKey());
        $events = $this->em->getEventManager();
        $events->addEventSubscriber(new GdprSubscriber(null, $encryptor, new EventDispatcher(), false));
        $observer = new class {
            public array $idsAtFlush = [];
            public array $dataAtFlush = [];

            public function onFlush(OnFlushEventArgs $args): void
            {
                $unitOfWork = $args->getObjectManager()->getUnitOfWork();
                foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
                    $this->idsAtFlush[] = $entity->id;
                    $changes = $unitOfWork->getEntityChangeSet($entity);
                    $this->dataAtFlush[spl_object_id($entity)] = $changes['email'][1]->getData();
                }
            }
        };
        $events->addEventListener(['onFlush'], $observer);

        $records = [];
        foreach (['first@example.invalid', 'second@example.invalid'] as $email) {
            $record = new EncryptionFixture();
            $record->email = (new PersonalData())->setData($email);
            $this->em->persist($record);
            $records[] = [$record, $email];
        }
        $this->em->flush();

        self::assertSame([null, null], $observer->idsAtFlush);
        self::assertNotSame($records[0][0]->id, $records[1][0]->id);
        foreach ($records as [$record, $email]) {
            self::assertNotNull($record->id);
            $stored = $this->readData($record->id)->getData();
            self::assertSame($observer->dataAtFlush[spl_object_id($record)], $stored);
            self::assertNotSame($email, $stored);
            self::assertSame($email, $encryptor->decrypt($stored, ''));
            self::assertSame($email, $record->email->getData());
        }
    }

    public function testAnExistingPlaintextValueIsEncryptedWhenItsEntityIsUpdated(): void
    {
        $encryptor = $this->makeEncryptor($this->makeKey());
        $this->em->getEventManager()->addEventSubscriber(new GdprSubscriber(null, $encryptor, new EventDispatcher(), false));

        $id = $this->insertData(self::EMAIL);
        $record = $this->em->find(EncryptionFixture::class, $id);
        ++$record->revision;
        $this->em->flush();

        $stored = $this->readData($id);
        self::assertTrue($stored->isEncrypted());
        self::assertNotSame(self::EMAIL, $stored->getData());
        self::assertSame(self::EMAIL, $encryptor->decrypt($stored->getData(), ''));
        self::assertSame(self::EMAIL, $record->email->getData());
    }

    public function testFailedFlushKeepsTheManagedValueReadable(): void
    {
        $encryptor = $this->makeEncryptor($this->makeKey());
        $this->em->getEventManager()->addEventSubscriber(new GdprSubscriber(null, $encryptor, new EventDispatcher(), false));
        $this->em->getConnection()->executeStatement(
            "CREATE TRIGGER reject_insert BEFORE INSERT ON gdpr_fixture BEGIN SELECT RAISE(ABORT, 'fixture write failure'); END"
        );
        $record = new EncryptionFixture();
        $record->email = (new PersonalData())->setData(self::EMAIL);
        $this->em->persist($record);

        try {
            $this->em->flush();
            self::fail('The fixture must reject the write.');
        } catch (DatabaseException) {
            self::assertSame(self::EMAIL, $record->email->getData());
        }
    }

    public function testRepairDryRunAndRepeatedRunPreserveCiphertextAndMetadata(): void
    {
        $encryptor = $this->makeEncryptor($this->makeKey());
        $storedCiphertext = $encryptor->encrypt(self::EMAIL, '');
        $ciphertext = $this->insertData($storedCiphertext);
        $plaintext = $this->insertData(self::EMAIL);
        $empty = $this->insertData(null);
        $unencrypted = (new PersonalData())->setData(self::EMAIL);
        $this->em->getConnection()->update('gdpr_fixture', [
            'public_name' => serialize($unencrypted),
        ], ['id' => $plaintext]);
        $command = $this->command($encryptor);
        $arguments = ['entity' => EncryptionFixture::class, 'field' => 'email'];

        self::assertSame(0, $command->execute($arguments + ['--dry-run' => true]), $command->getDisplay());
        self::assertStringContainsString('Would encrypt 1 value', $command->getDisplay());
        self::assertStringContainsString('Would repair 1 encryption flag', $command->getDisplay());
        self::assertSame(self::EMAIL, $this->readData($plaintext)->getData());
        self::assertFalse($this->readData($plaintext)->isEncrypted());
        self::assertFalse($this->readData($ciphertext)->isEncrypted());

        self::assertSame(0, $command->execute($arguments), $command->getDisplay());
        $repaired = $this->readData($plaintext);
        self::assertSame(self::EMAIL, $encryptor->decrypt($repaired->getData(), ''));
        self::assertTrue($repaired->isEncrypted());
        self::assertSame('Fixture purpose', $repaired->getPurposeFor());
        self::assertSame('2001-01-01', $repaired->getCreatedOn()->format('Y-m-d'));
        self::assertSame('2002-01-01', $repaired->getUpdatedOn()->format('Y-m-d'));
        self::assertSame($storedCiphertext, $this->readData($ciphertext)->getData());
        self::assertTrue($this->readData($ciphertext)->isEncrypted());
        self::assertNull($this->readData($empty)->getData());

        self::assertSame(0, $command->execute([]), $command->getDisplay());
        self::assertStringContainsString('Encrypted 0 value', $command->getDisplay());
        self::assertStringNotContainsString('Repaired', $command->getDisplay());
        self::assertSame($repaired->getData(), $this->readData($plaintext)->getData());
        self::assertSame(self::EMAIL, $this->readData($plaintext, 'public_name')->getData());
        self::assertFalse($this->readData($plaintext, 'public_name')->isEncrypted());
    }

    public function testRepairContinuesPastTheFirstBatch(): void
    {
        $encryptor = $this->makeEncryptor($this->makeKey());
        for ($row = 0; $row < 251; ++$row) {
            $last = $this->insertData(self::EMAIL);
        }

        $command = $this->command($encryptor);
        self::assertSame(0, $command->execute([]), $command->getDisplay());
        self::assertStringContainsString('Encrypted 251 value', $command->getDisplay());
        self::assertSame(self::EMAIL, $encryptor->decrypt($this->readData($last)->getData(), ''));
    }

    public function testCbcRotationFromTheConfiguredKeyAndPreviousKeyFile(): void
    {
        $previousKey = $this->makeKey();
        $nextKey = $this->makeKey();
        $previous = $this->makeEncryptor($previousKey);
        $next = $this->makeEncryptor($nextKey);
        $ciphertext = $previous->encrypt(self::EMAIL, '');
        $id = $this->insertData($ciphertext);
        $plaintext = $this->insertData(self::EMAIL);
        $this->em->getConnection()->update('gdpr_fixture', [
            'public_name' => serialize((new PersonalData())->setData($ciphertext)),
        ], ['id' => $id]);

        $command = $this->command($previous);
        $keyFile = $this->makeKeyFile($nextKey);
        try {
            self::assertSame(0, $command->execute(['--new-key-file' => $keyFile, '--dry-run' => true]), $command->getDisplay());
            self::assertSame($ciphertext, $this->readData($id)->getData());
            self::assertSame(0, $command->execute(['--new-key-file' => $keyFile]), $command->getDisplay());
        } finally {
            unlink($keyFile);
        }

        self::assertSame(self::EMAIL, $next->decrypt($this->readData($id)->getData(), ''));
        self::assertSame(self::EMAIL, $next->decrypt($this->readData($plaintext)->getData(), ''));
        self::assertSame(self::EMAIL, $next->decrypt($this->readData($id, 'public_name')->getData(), ''));

        $command = $this->command($previous);
        $keyFile = $this->makeKeyFile($nextKey);
        try {
            self::assertSame(0, $command->execute(['--previous-key-file' => $keyFile]), $command->getDisplay());
        } finally {
            unlink($keyFile);
        }
        self::assertSame(self::EMAIL, $previous->decrypt($this->readData($id)->getData(), ''));
    }

    public function testAuthenticatedRotationRollsBackAndSkipsAlreadyRotatedValues(): void
    {
        $previous = $this->makeEncryptor($this->makeKey(), AesGcmEncryptor::class);
        $nextKey = $this->makeKey();
        $next = $this->makeEncryptor($nextKey, AesGcmEncryptor::class);
        $ciphertext = $previous->encrypt(self::EMAIL, '');
        $old = $this->insertData($ciphertext);
        $alreadyRotated = $next->encrypt(self::EMAIL, '');
        $new = $this->insertData($alreadyRotated);
        $invalid = $this->insertData('<ENC>');
        $command = $this->command($previous);
        $keyFile = $this->makeKeyFile($nextKey);

        try {
            self::assertSame(1, $command->execute(['--new-key-file' => $keyFile]), $command->getDisplay());
            self::assertSame($ciphertext, $this->readData($old)->getData());
            self::assertSame($alreadyRotated, $this->readData($new)->getData());
            self::assertFalse($this->readData($new)->isEncrypted());

            $this->em->getConnection()->delete('gdpr_fixture', ['id' => $invalid]);
            self::assertSame(0, $command->execute(['--new-key-file' => $keyFile]), $command->getDisplay());
            self::assertSame(self::EMAIL, $next->decrypt($this->readData($old)->getData(), ''));
            self::assertSame($alreadyRotated, $this->readData($new)->getData());
            self::assertTrue($this->readData($new)->isEncrypted());
            self::assertSame(0, $command->execute(['--new-key-file' => $keyFile]), $command->getDisplay());
            self::assertStringContainsString('Encrypted 0 value', $command->getDisplay());
        } finally {
            unlink($keyFile);
        }
    }

    private function makeKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    private function makeKeyFile(string $key): string
    {
        $file = tempnam(sys_get_temp_dir(), 'gdpr-key-');
        file_put_contents($file, $key);

        return $file;
    }

    private function makeEncryptor(string $key, string $class = AesCbcEncryptor::class): EncryptorInterface
    {
        return (new EncryptorFactory(new EventDispatcher()))->createService($key, '', $class);
    }

    private function command(EncryptorInterface $encryptor): CommandTester
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->em);

        return new CommandTester(new ReencryptDataCommand($registry, $encryptor, false, ''));
    }

    private function insertData(?string $value): int
    {
        $data = (new PersonalData())
            ->setData($value)
            ->setPurposeFor('Fixture purpose')
            ->setCreatedOn(new \DateTime('2001-01-01'))
            ->setUpdatedOn(new \DateTime('2002-01-01'));
        $this->em->getConnection()->insert('gdpr_fixture', ['email' => serialize($data), 'revision' => 0]);

        return (int) $this->em->getConnection()->lastInsertId();
    }

    private function readData(int $id, string $column = 'email'): PersonalData
    {
        $connection = $this->em->getConnection();
        $raw = $connection->fetchOne('SELECT '.$column.' FROM gdpr_fixture WHERE id = ?', [$id]);

        return Type::getType(PersonalDataType::NAME)->convertToPHPValue($raw, $connection->getDatabasePlatform());
    }
}

#[ORM\Entity]
#[ORM\Table(name: 'gdpr_fixture')]
class EncryptionFixture
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    public ?int $id = null;

    #[ORM\Column(type: 'personal_data', nullable: true, options: ['isEncrypted' => true])]
    public ?PersonalData $email = null;

    #[ORM\Embedded(class: EncryptionFixturePreferences::class, columnPrefix: 'preferences_')]
    public EncryptionFixturePreferences $preferences;

    #[ORM\Column(name: 'public_name', type: 'personal_data', nullable: true, options: ['isEncrypted' => false])]
    public ?PersonalData $publicName = null;

    #[ORM\Column(type: 'integer')]
    public int $revision = 0;

    public function __construct()
    {
        $this->preferences = new EncryptionFixturePreferences();
    }
}

#[ORM\Embeddable]
class EncryptionFixturePreferences
{
    #[ORM\Column(type: 'personal_data', nullable: true, options: ['isEncrypted' => true])]
    public ?PersonalData $email = null;
}
