<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Danilocgsilva\EntityCloneCli\Command\GetEntryCommand;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use PDO;

class GetEntryCommandTest extends TestCase
{
    public function testExecuteDisplaysEntryFieldsInATable(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $pdo = $this->createStub(PDO::class);
        $command = new class($entityManager, $pdo) extends GetEntryCommand {
            public array $requestedEntry = [];

            public function __construct(
                private EntityManagerInterface $entityManager,
                private PDO $pdo
            )
            {
                parent::__construct();
            }

            protected function createEntityManager(): EntityManagerInterface
            {
                return $this->entityManager;
            }

            protected function getPdoFromDatabaseAccessId(
                int $connectionId,
                EntityManagerInterface $entityManager
            ): PDO {
                return $this->pdo;
            }

            protected function getEntry(
                PDO $pdo,
                int $connectionId,
                string $databaseName,
                string $tableName,
                int $entryId,
                EntityManagerInterface $entityManager
            ): object {
                $this->requestedEntry = [$connectionId, $databaseName, $tableName, $entryId];

                return (object) [
                    'id' => $entryId,
                    'name' => 'Ada',
                    'active' => true,
                    'deleted_at' => null,
                ];
            }
        };
        $tester = new CommandTester($command);
        $tester->setInputs(['no']);

        $tester->execute([
            '--connection-id' => '42',
            '--database-name' => 'app',
            '--table-name' => 'users',
            '--entry-id' => '7',
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame([42, 'app', 'users', 7], $command->requestedEntry);
        self::assertStringContainsString('Field', $tester->getDisplay());
        self::assertStringContainsString('Value', $tester->getDisplay());
        self::assertStringContainsString('Display only foreign-key fields?', $tester->getDisplay());
        self::assertStringContainsString('Ada', $tester->getDisplay());
        self::assertStringContainsString('true', $tester->getDisplay());
        self::assertStringContainsString('NULL', $tester->getDisplay());
    }

    public function testExecuteCanDisplayOnlyForeignKeyFields(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $pdo = $this->createStub(PDO::class);
        $command = new class($entityManager, $pdo) extends GetEntryCommand {
            public array $foreignKeys = [['column_name' => 'user_id']];

            public function __construct(
                private EntityManagerInterface $entityManager,
                private PDO $pdo
            ) {
                parent::__construct();
            }

            protected function createEntityManager(): EntityManagerInterface
            {
                return $this->entityManager;
            }

            protected function getPdoFromDatabaseAccessId(
                int $connectionId,
                EntityManagerInterface $entityManager
            ): PDO {
                return $this->pdo;
            }

            protected function getEntry(
                PDO $pdo,
                int $connectionId,
                string $databaseName,
                string $tableName,
                int $entryId,
                EntityManagerInterface $entityManager
            ): object {
                return (object) [
                    'id' => $entryId,
                    'user_id' => 17,
                    'display_name' => 'Ada',
                ];
            }

            protected function getTableForeignKeys(PDO $pdo, string $databaseName, string $tableName): array
            {
                return $this->foreignKeys;
            }
        };
        $tester = new CommandTester($command);
        $options = [
            '--connection-id' => '42',
            '--database-name' => 'app',
            '--table-name' => 'users',
            '--entry-id' => '7',
            '--foreign-keys-only' => true,
        ];

        $tester->execute($options);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('user_id', $tester->getDisplay());
        self::assertStringContainsString('17', $tester->getDisplay());
        self::assertStringNotContainsString('display_name', $tester->getDisplay());
        self::assertStringNotContainsString('Ada', $tester->getDisplay());

        $optionsWithoutFlag = array_diff_key($options, ['--foreign-keys-only' => true]);
        $tester->setInputs(['yes']);
        $tester->execute($optionsWithoutFlag);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Display only foreign-key fields?', $tester->getDisplay());
        self::assertStringContainsString('user_id', $tester->getDisplay());
        self::assertStringNotContainsString('display_name', $tester->getDisplay());

        $command->foreignKeys = [];
        $tester->setInputs(['yes']);
        $tester->execute($optionsWithoutFlag);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('No foreign-key fields found', $tester->getDisplay());
    }

    public function testExecuteRejectsANonNumericEntryId(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $pdo = $this->createStub(PDO::class);
        $command = new class($entityManager, $pdo) extends GetEntryCommand {
            public function __construct(
                private EntityManagerInterface $entityManager,
                private PDO $pdo
            )
            {
                parent::__construct();
            }

            protected function createEntityManager(): EntityManagerInterface
            {
                return $this->entityManager;
            }

            protected function getPdoFromDatabaseAccessId(
                int $connectionId,
                EntityManagerInterface $entityManager
            ): PDO {
                return $this->pdo;
            }
        };
        $tester = new CommandTester($command);

        $tester->execute([
            '--connection-id' => '42',
            '--database-name' => 'app',
            '--table-name' => 'users',
            '--entry-id' => 'abc',
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Entry ID must be a positive integer.', $tester->getDisplay());
    }
}
