<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Danilocgsilva\EntityCloneCli\Command\CheckEntityIntegrityCommand;
use Doctrine\ORM\EntityManagerInterface;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class CheckEntityIntegrityCommandTest extends TestCase
{
    public function testRelatedEntityLookupUsesReferencedColumnAndBoundValue(): void
    {
        $statement = $this->createMock(\PDOStatement::class);
        $statement->expects(self::once())
            ->method('execute')
            ->with([':value' => 'C-12'])
            ->willReturn(true);
        $statement->expects(self::once())
            ->method('fetchColumn')
            ->willReturn(1);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('prepare')
            ->with('SELECT 1 FROM `refer``enced`.`parent``table` WHERE `parent``code` = :value LIMIT 1')
            ->willReturn($statement);

        $command = new class extends CheckEntityIntegrityCommand {
            public function checkLookup(PDO $pdo): bool
            {
                return $this->relatedEntityExists($pdo, 'refer`enced', 'parent`table', 'parent`code', 'C-12');
            }
        };

        self::assertTrue($command->checkLookup($pdo));
    }

    public function testListsValuesAndIntegrityForSelectedEntryForeignKeys(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $pdo = $this->createStub(PDO::class);
        $command = new class($entityManager, $pdo) extends CheckEntityIntegrityCommand {
            public ?int $selectedRecordId = null;
            public array $checkedReferences = [];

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

            protected function listDatabases(PDO $pdo): array
            {
                return ['app'];
            }

            protected function listTables(PDO $pdo, string $databaseName): array
            {
                return ['orders'];
            }

            protected function getEntry(PDO $pdo, string $databaseName, string $tableName, int $recordId): object
            {
                $this->selectedRecordId = $recordId;

                return (object) [
                    'customer_code' => 'C-12',
                    'legacy_customer_id' => 999,
                    'optional_id' => null,
                    'blank_id' => '',
                ];
            }

            protected function getTableForeignKeys(PDO $pdo, string $databaseName, string $tableName): array
            {
                return [
                    [
                        'column_name' => 'customer_code',
                        'referenced_database_name' => 'crm',
                        'referenced_table_name' => 'customers',
                        'referenced_column_name' => 'external_code',
                    ],
                    [
                        'column_name' => 'legacy_customer_id',
                        'referenced_database_name' => 'crm',
                        'referenced_table_name' => 'customers',
                        'referenced_column_name' => 'id',
                    ],
                    [
                        'column_name' => 'optional_id',
                        'referenced_database_name' => 'app',
                        'referenced_table_name' => 'optional_records',
                        'referenced_column_name' => 'id',
                    ],
                    [
                        'column_name' => 'blank_id',
                        'referenced_database_name' => 'app',
                        'referenced_table_name' => 'blank_records',
                        'referenced_column_name' => 'id',
                    ],
                ];
            }

            protected function relatedEntityExists(
                PDO $pdo,
                string $referencedDatabase,
                string $referencedTable,
                string $referencedColumn,
                mixed $value
            ): bool {
                $this->checkedReferences[] = [
                    $referencedDatabase,
                    $referencedTable,
                    $referencedColumn,
                    $value,
                ];

                return $value === 'C-12';
            }
        };
        $tester = new CommandTester($command);

        $tester->execute([
            '--connection-id' => '17',
            '--database-name' => 'app',
            '--table-name' => 'orders',
            '--record-id' => '42',
        ]);

        $output = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(42, $command->selectedRecordId);
        self::assertSame([
            ['crm', 'customers', 'external_code', 'C-12'],
            ['crm', 'customers', 'id', 999],
        ], $command->checkedReferences);
        self::assertStringContainsString('Foreign Key Field', $output);
        self::assertStringContainsString('Current Value', $output);
        self::assertStringContainsString('customer_code', $output);
        self::assertStringContainsString('C-12', $output);
        self::assertStringContainsString('crm.customers.external_code', $output);
        self::assertStringContainsString('Related entity exists', $output);
        self::assertStringContainsString('legacy_customer_id', $output);
        self::assertStringContainsString('999', $output);
        self::assertStringContainsString('crm.customers.id', $output);
        self::assertStringContainsString('Related entity not found', $output);
        self::assertStringContainsString('optional_id', $output);
        self::assertStringContainsString('NULL', $output);
        self::assertStringContainsString('Empty', $output);
        self::assertStringContainsString(
            "php bin/console app:check-entity-integrity --connection-id='17' "
            . "--database-name='app' --table-name='orders' --record-id='42' --no-interaction",
            $output
        );
    }

    public function testPromptsForRecordIdWhenOptionIsOmitted(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $pdo = $this->createStub(PDO::class);
        $command = new class($entityManager, $pdo) extends CheckEntityIntegrityCommand {
            public ?int $selectedRecordId = null;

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

            protected function listDatabases(PDO $pdo): array
            {
                return ['app'];
            }

            protected function listTables(PDO $pdo, string $databaseName): array
            {
                return ['orders'];
            }

            protected function getEntry(PDO $pdo, string $databaseName, string $tableName, int $recordId): object
            {
                $this->selectedRecordId = $recordId;
                return (object) [];
            }

            protected function getTableForeignKeys(PDO $pdo, string $databaseName, string $tableName): array
            {
                return [];
            }
        };
        $tester = new CommandTester($command);
        $tester->setInputs(['42']);

        $tester->execute([
            '--connection-id' => '17',
            '--database-name' => 'app',
            '--table-name' => 'orders',
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(42, $command->selectedRecordId);
        self::assertStringContainsString('Please enter the record ID:', $tester->getDisplay());
    }
}
