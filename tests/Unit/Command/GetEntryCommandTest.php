<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Danilocgsilva\EntityCloneCli\Command\GetEntryCommand;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use PDO;
use PDOStatement;

class GetEntryCommandTest extends TestCase
{
    #[DataProvider('interactiveSelections')]
    public function testExecuteAcceptsDatabaseAndTableNumbersOrNames(
        string $databaseSelection,
        string $tableSelection
    ): void {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $databaseStatement = $this->createMock(PDOStatement::class);
        $databaseStatement->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['archive', 'app']);
        $tableStatement = $this->createMock(PDOStatement::class);
        $tableStatement->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['users', 'accounts']);

        $pdo = $this->getMockBuilder(PDO::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['query', 'exec'])
            ->getMock();
        $pdo->method('query')->willReturnCallback(
            static fn(string $query): PDOStatement => match ($query) {
                'SHOW DATABASES' => $databaseStatement,
                'SHOW TABLES' => $tableStatement,
                default => throw new \LogicException("Unexpected query: {$query}"),
            }
        );
        $pdo->method('exec')->with('USE `app`')->willReturn(0);

        $command = new class($entityManager, $pdo) extends GetEntryCommand {
            public array $requestedEntry = [];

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
                $this->requestedEntry = [$databaseName, $tableName];
                return (object) ['id' => $entryId];
            }

            protected function getTableForeignKeys(PDO $pdo, string $databaseName, string $tableName): array
            {
                return [];
            }
        };
        $tester = new CommandTester($command);
        $tester->setInputs([$databaseSelection, $tableSelection, 'no']);

        $tester->execute([
            '--connection-id' => '42',
            '--entry-id' => '7',
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(['app', 'users'], $command->requestedEntry);
        self::assertStringContainsString(
            'Pick a database number or enter the database name:',
            $tester->getDisplay()
        );
        self::assertStringContainsString(
            'Pick a table number or enter the table name:',
            $tester->getDisplay()
        );
    }

    public static function interactiveSelections(): array
    {
        return [
            'numbers' => ['1', '2'],
            'names' => ['app', 'users'],
        ];
    }

    public function testExecutePrintsPartialReplayCommandAfterInvalidTableSelection(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $databaseStatement = $this->createMock(PDOStatement::class);
        $databaseStatement->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['app']);
        $tableStatement = $this->createMock(PDOStatement::class);
        $tableStatement->method('fetchAll')
            ->with(PDO::FETCH_COLUMN)
            ->willReturn(['users']);

        $pdo = $this->getMockBuilder(PDO::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['query', 'exec'])
            ->getMock();
        $pdo->method('query')->willReturnCallback(
            static fn(string $query): PDOStatement => match ($query) {
                'SHOW DATABASES' => $databaseStatement,
                'SHOW TABLES' => $tableStatement,
                default => throw new \LogicException("Unexpected query: {$query}"),
            }
        );
        $pdo->method('exec')->with('USE `app`')->willReturn(0);

        $command = new class($entityManager, $pdo) extends GetEntryCommand {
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
        };
        $tester = new CommandTester($command);
        $tester->setInputs(['app', 'invalid']);

        $tester->execute([
            '--connection-id' => '42',
            '--entry-id' => '7',
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Invalid selection.', $tester->getDisplay());
        self::assertStringContainsString(
            "php bin/console app:get-entry --connection-id='42' --database-name='app' --no-interaction",
            $tester->getDisplay()
        );
        self::assertStringNotContainsString('--table-name=', $tester->getDisplay());
        self::assertStringNotContainsString('--entry-id=', $tester->getDisplay());
    }

    public function testExecutePrintsReplayCommandWhenAnExceptionOccurs(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $pdo = $this->createStub(PDO::class);
        $command = new class($entityManager, $pdo) extends GetEntryCommand {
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
                throw new \RuntimeException('Lookup failed.');
            }
        };
        $tester = new CommandTester($command);

        $tester->execute([
            '--connection-id' => '42',
            '--database-name' => 'app',
            '--table-name' => 'users',
            '--entry-id' => '7',
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Lookup failed.', $tester->getDisplay());
        self::assertStringContainsString(
            "php bin/console app:get-entry --connection-id='42' --database-name='app' "
            . "--table-name='users' --entry-id='7' --no-interaction",
            $tester->getDisplay()
        );
    }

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
                    'owner_id' => 17,
                ];
            }

            protected function getTableForeignKeys(PDO $pdo, string $databaseName, string $tableName): array
            {
                return [[
                    'column_name' => 'owner_id',
                    'referenced_database_name' => 'identity',
                    'referenced_table_name' => 'users',
                    'referenced_column_name' => 'id',
                ]];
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
        self::assertStringContainsString('Referenced Table', $tester->getDisplay());
        self::assertMatchesRegularExpression('/owner_id\s+17\s+identity\.users/', $tester->getDisplay());
        self::assertStringContainsString('Display only foreign-key fields?', $tester->getDisplay());
        self::assertStringContainsString('Ada', $tester->getDisplay());
        self::assertStringContainsString('true', $tester->getDisplay());
        self::assertStringContainsString('NULL', $tester->getDisplay());
        self::assertStringContainsString(
            "php bin/console app:get-entry --connection-id='42' --database-name='app' "
            . "--table-name='users' --entry-id='7' --no-interaction",
            $tester->getDisplay()
        );
    }

    public function testExecuteCanDisplayOnlyForeignKeyFields(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $pdo = $this->createStub(PDO::class);
        $command = new class($entityManager, $pdo) extends GetEntryCommand {
            public array $foreignKeys = [[
                'column_name' => 'user_id',
                'referenced_database_name' => 'app',
                'referenced_table_name' => 'users',
                'referenced_column_name' => 'id',
            ]];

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
        self::assertStringContainsString(
            "--entry-id='7' --foreign-keys-only --no-interaction",
            $tester->getDisplay()
        );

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
