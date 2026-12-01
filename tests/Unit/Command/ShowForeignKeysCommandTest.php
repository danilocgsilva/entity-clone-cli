<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli\Tests\Unit\Command;

use Danilocgsilva\EntityCloneCli\Command\ShowForeignKeysCommand;
use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;

class ShowForeignKeysCommandTest extends TestCase
{
    public function testListsConnectionsBeforePromptingForConnectionId(): void
    {
        $connection = new DatabaseAccess();
        $connection->setId(17);
        $connection->setName('Available connection');

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findAll')->willReturn([$connection]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')
            ->with(DatabaseAccess::class)
            ->willReturn($repository);

        $command = new class($entityManager) extends ShowForeignKeysCommand {
            public function __construct(private EntityManagerInterface $entityManager)
            {
                parent::__construct();
            }

            protected function createEntityManager(): EntityManagerInterface
            {
                return $this->entityManager;
            }
        };
        $tester = new CommandTester($command);
        $tester->setInputs(['']);

        $tester->execute([]);

        $output = $tester->getDisplay();
        $connectionsPosition = strpos($output, 'Available connection');
        $promptPosition = strpos($output, 'Please enter the connection ID:');

        $this->assertNotFalse($connectionsPosition);
        $this->assertNotFalse($promptPosition);
        $this->assertLessThan($promptPosition, $connectionsPosition);
    }

    #[DataProvider('optionSelections')]
    public function testSelectsDatabaseAndTableFromAvailableOptions(
        string $databaseSelection,
        string $tableSelection,
        string $expectedDatabase,
        string $expectedTable
    ): void
    {
        $connection = new DatabaseAccess();
        $connection->setId(17);
        $connection->setName('Available connection');

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findAll')->willReturn([$connection]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')
            ->with(DatabaseAccess::class)
            ->willReturn($repository);

        $pdo = $this->createMock(\PDO::class);
        $command = new class($entityManager, $pdo) extends ShowForeignKeysCommand {
            public ?string $selectedDatabase = null;
            public ?string $selectedTable = null;

            public function __construct(
                private EntityManagerInterface $entityManager,
                private \PDO $pdo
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
            ): \PDO {
                return $this->pdo;
            }

            protected function listDatabases(\PDO $pdo): array
            {
                return ['archive_db', 'app_db'];
            }

            protected function listTables(\PDO $pdo, string $databaseName): array
            {
                return ['users', 'accounts'];
            }

            protected function getTableForeignKeys(
                \PDO $pdo,
                string $databaseName,
                string $tableName
            ): array {
                $this->selectedDatabase = $databaseName;
                $this->selectedTable = $tableName;
                return [];
            }
        };
        $tester = new CommandTester($command);
        $tester->setInputs(['17', $databaseSelection, $tableSelection]);

        $tester->execute([]);

        $output = $tester->getDisplay();
        $tablePosition = strpos($output, $expectedTable);
        $tablePromptPosition = strpos($output, 'Pick a table number or enter the table name:');
        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame($expectedDatabase, $command->selectedDatabase);
        $this->assertSame($expectedTable, $command->selectedTable);
        $this->assertStringNotContainsString('Enter database name:', $output);
        $this->assertStringNotContainsString('Enter table name:', $output);
        $this->assertNotFalse($tablePosition);
        $this->assertNotFalse($tablePromptPosition);
        $this->assertLessThan($tablePromptPosition, $tablePosition);
        $this->assertStringContainsString(
            "No foreign keys found for table '{$expectedTable}' in database '{$expectedDatabase}'",
            $output
        );
        $this->assertStringContainsString(
            "php bin/console app:show-foreign-keys --connection-id='17' "
            . "--database-name='{$expectedDatabase}' --table-name='{$expectedTable}' --no-interaction",
            $output
        );
    }

    public static function optionSelections(): array
    {
        return [
            'database and table numbers' => ['1', '2', 'app_db', 'users'],
            'database name and table number' => ['app_db', '2', 'app_db', 'users'],
            'database number and table name' => ['1', 'accounts', 'app_db', 'accounts'],
        ];
    }
}
