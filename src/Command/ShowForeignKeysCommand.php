<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Danilocgsilva\EntityClone\Domain;
use Doctrine\ORM\EntityManagerInterface;
use Danilocgsilva\EntityCloneCli\Helpers;
use PDO;

#[AsCommand(
    name: 'app:show-foreign-keys',
    description: 'Show foreign keys for a table in a database connection.'
)]
class ShowForeignKeysCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('connection-id', 'c', InputOption::VALUE_REQUIRED, 'Database connection ID')
            ->addOption('database-name', 'd', InputOption::VALUE_REQUIRED, 'Database name')
            ->addOption('table-name', 't', InputOption::VALUE_REQUIRED, 'Table name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Foreign Keys Information');

        $entityManager = $this->createEntityManager();
        $options = $this->initializeOptions($input, $io, $entityManager);
        if ($options === null) {
            return Command::FAILURE;
        }

        [$connectionId, $databaseName, $tableName] = $options;

        try {
            $pdo = $this->getPdoFromDatabaseAccessId((int) $connectionId, $entityManager);
            $foreignKeys = $this->getTableForeignKeys($pdo, $databaseName, $tableName);

            if (empty($foreignKeys)) {
                $io->info("No foreign keys found for table '{$tableName}' in database '{$databaseName}'");
            } else {
                $io->section("Foreign Keys for table '{$tableName}'");

                $tableRows = [];
                foreach ($foreignKeys as $foreignKey) {
                    $tableRows[] = [
                        $foreignKey['column_name'],
                        $foreignKey['referenced_table_name'],
                        $foreignKey['referenced_column_name']
                    ];
                }

                $io->table(
                    ['Column Name', 'Referenced Table', 'Referenced Column'],
                    $tableRows
                );
            }

            $this->writeReplayCommand($io, $connectionId, $databaseName, $tableName);
        } catch (\Exception $e) {
            $io->error('Error retrieving foreign keys: ' . $e->getMessage());
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function writeReplayCommand(
        SymfonyStyle $io,
        int $connectionId,
        string $databaseName,
        string $tableName
    ): void {
        $command = sprintf(
            'php bin/console app:show-foreign-keys --connection-id=%s --database-name=%s --table-name=%s --no-interaction',
            escapeshellarg((string) $connectionId),
            escapeshellarg($databaseName),
            escapeshellarg($tableName)
        );

        $io->section('To repeat this command, run:');
        $io->writeln($command);
    }

    private function initializeOptions(
        InputInterface $input,
        SymfonyStyle $io,
        EntityManagerInterface $entityManager
    ): ?array
    {
        $connectionId = $this->askConnectionId($input, $io, $entityManager);
        if (!$connectionId) {
            return null;
        }

        $pdo = $this->getPdoFromDatabaseAccessId((int) $connectionId, $entityManager);
        $databases = $this->listDatabases($pdo);
        
        if (empty($databases)) {
            $io->error('No databases found for this connection.');
            return null;
        }
        
        sort($databases);
        
        $databaseName = $this->requireOptionByNumber(
            $input,
            $io,
            'database-name',
            'Pick a database number or enter the database name:',
            $databases,
            true
        );
        if (!$databaseName) {
            return null;
        }

        $tables = $this->listTables($pdo, $databaseName);
        if (empty($tables)) {
            $io->error("No tables found in database '{$databaseName}'.");
            return null;
        }

        sort($tables);
        $tableName = $this->requireOptionByNumber(
            $input,
            $io,
            'table-name',
            'Pick a table number or enter the table name:',
            $tables,
            true
        );
        if (!$tableName) {
            return null;
        }

        return [
            (int) $connectionId,
            $databaseName,
            $tableName
        ];
    }

    protected function getPdoFromDatabaseAccessId(
        int $connectionId,
        EntityManagerInterface $entityManager
    ): PDO {
        return Helpers::createPdoFromDatabaseAccessId($connectionId, $entityManager);
    }

    protected function listDatabases(PDO $pdo): array
    {
        $stmt = $pdo->query('SHOW DATABASES');
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    protected function listTables(PDO $pdo, string $databaseName): array
    {
        return (new Domain($pdo))->listTables($databaseName);
    }

    protected function getTableForeignKeys(PDO $pdo, string $databaseName, string $tableName): array
    {
        return (new Domain($pdo))->getTableForeignKeys($databaseName, $tableName);
    }
}
