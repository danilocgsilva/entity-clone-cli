<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli\Command;

use Danilocgsilva\EntityClone\Domain;
use Danilocgsilva\EntityCloneCli\Helpers;
use Doctrine\ORM\EntityManagerInterface;
use PDO;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:check-entity-integrity',
    description: 'Check the first-level foreign-key references for a database record.'
)]
class CheckEntityIntegrityCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('connection-id', 'c', InputOption::VALUE_REQUIRED, 'Database connection ID')
            ->addOption('database-name', 'd', InputOption::VALUE_REQUIRED, 'Database name')
            ->addOption('table-name', 't', InputOption::VALUE_REQUIRED, 'Table name')
            ->addOption('record-id', 'i', InputOption::VALUE_REQUIRED, 'Record ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Entity Integrity Check');
        $connectionId = null;
        $databaseName = null;
        $tableName = null;
        $recordId = null;

        try {
            $entityManager = $this->createEntityManager();
            $connectionId = $this->askConnectionId($input, $io, $entityManager);
            if (!$connectionId) {
                return Command::FAILURE;
            }

            $pdo = $this->getPdoFromDatabaseAccessId($connectionId, $entityManager);
            $databases = $this->listDatabases($pdo);
            if ($databases === []) {
                $io->error('No databases found for this connection.');
                return Command::FAILURE;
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
                return Command::FAILURE;
            }

            $tables = $this->listTables($pdo, $databaseName);
            if ($tables === []) {
                $io->error("No tables found in database '{$databaseName}'.");
                return Command::FAILURE;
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
                return Command::FAILURE;
            }

            $requestedRecordId = $this->requireOption(
                $input,
                $io,
                'record-id',
                'Please enter the record ID:'
            );
            $validatedRecordId = $requestedRecordId === null
                ? false
                : filter_var($requestedRecordId, FILTER_VALIDATE_INT);
            if ($validatedRecordId === false || $validatedRecordId < 1) {
                $io->error('Record ID must be a positive integer.');
                return Command::FAILURE;
            }
            $recordId = $validatedRecordId;

            $entry = $this->getEntry($pdo, $databaseName, $tableName, $recordId);
            $foreignKeys = $this->getTableForeignKeys($pdo, $databaseName, $tableName);

            if ($foreignKeys === []) {
                $io->info("No foreign keys found for record {$recordId} in '{$databaseName}.{$tableName}'.");
                return Command::SUCCESS;
            }

            $properties = get_object_vars($entry);
            $rows = [];
            foreach ($foreignKeys as $foreignKey) {
                $field = $foreignKey['column_name'];
                if (!array_key_exists($field, $properties)) {
                    throw new \RuntimeException("Foreign-key field '{$field}' was not returned for the record.");
                }

                $value = $properties[$field];
                $referencedDatabase = $foreignKey['referenced_database_name'] ?? $databaseName;
                $referencedTable = $foreignKey['referenced_table_name'];
                $referencedColumn = $foreignKey['referenced_column_name'];
                if ($value === null || $value === '') {
                    $status = 'Empty';
                } else {
                    $exists = $this->relatedEntityExists(
                        $pdo,
                        $referencedDatabase,
                        $referencedTable,
                        $referencedColumn,
                        $value
                    );
                    $status = $exists ? 'Related entity exists' : 'Related entity not found';
                }

                $rows[] = [
                    $field,
                    $this->formatValue($value),
                    "{$referencedDatabase}.{$referencedTable}.{$referencedColumn}",
                    $status,
                ];
            }

            $io->table(['Foreign Key Field', 'Current Value', 'References', 'Status'], $rows);
            return Command::SUCCESS;
        } catch (\Exception $e) {
            $io->error('Error checking entity integrity: ' . $e->getMessage());
            return Command::FAILURE;
        } finally {
            $this->writeReplayCommand($io, $connectionId, $databaseName, $tableName, $recordId);
        }
    }

    private function writeReplayCommand(
        SymfonyStyle $io,
        ?int $connectionId,
        ?string $databaseName,
        ?string $tableName,
        ?int $recordId
    ): void {
        $command = 'php bin/console app:check-entity-integrity';
        foreach ([
            'connection-id' => $connectionId,
            'database-name' => $databaseName,
            'table-name' => $tableName,
            'record-id' => $recordId,
        ] as $option => $value) {
            if ($value !== null && $value !== '') {
                $command .= sprintf(' --%s=%s', $option, escapeshellarg((string) $value));
            }
        }
        $command .= ' --no-interaction';

        $io->section('To repeat this command, run:');
        $io->writeln($command);
    }

    protected function getPdoFromDatabaseAccessId(
        int $connectionId,
        EntityManagerInterface $entityManager
    ): PDO {
        return Helpers::createPdoFromDatabaseAccessId($connectionId, $entityManager);
    }

    protected function listDatabases(PDO $pdo): array
    {
        $statement = $pdo->query('SHOW DATABASES');
        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    protected function listTables(PDO $pdo, string $databaseName): array
    {
        return (new Domain($pdo))->listTables($databaseName);
    }

    protected function getTableForeignKeys(PDO $pdo, string $databaseName, string $tableName): array
    {
        return (new Domain($pdo))->getTableForeignKeys($databaseName, $tableName);
    }

    protected function getEntry(PDO $pdo, string $databaseName, string $tableName, int $recordId): object
    {
        $quotedDatabase = str_replace('`', '``', $databaseName);
        $quotedTable = str_replace('`', '``', $tableName);
        $statement = $pdo->prepare(
            "SELECT * FROM `{$quotedDatabase}`.`{$quotedTable}` WHERE `id` = :id LIMIT 1"
        );
        if ($statement === false) {
            throw new \RuntimeException('Unable to prepare the record lookup.');
        }
        if (!$statement->execute([':id' => $recordId])) {
            throw new \RuntimeException('Unable to execute the record lookup.');
        }

        $record = $statement->fetch(PDO::FETCH_OBJ);
        if (!is_object($record)) {
            throw new \RuntimeException(
                "Record with ID {$recordId} not found in table {$databaseName}.{$tableName}."
            );
        }

        return $record;
    }

    protected function relatedEntityExists(
        PDO $pdo,
        string $referencedDatabase,
        string $referencedTable,
        string $referencedColumn,
        mixed $value
    ): bool {
        $quotedDatabase = str_replace('`', '``', $referencedDatabase);
        $quotedTable = str_replace('`', '``', $referencedTable);
        $quotedColumn = str_replace('`', '``', $referencedColumn);
        $statement = $pdo->prepare(
            "SELECT 1 FROM `{$quotedDatabase}`.`{$quotedTable}` "
            . "WHERE `{$quotedColumn}` = :value LIMIT 1"
        );
        if ($statement === false) {
            throw new \RuntimeException('Unable to prepare the related-entity lookup.');
        }
        if (!$statement->execute([':value' => $value])) {
            throw new \RuntimeException('Unable to execute the related-entity lookup.');
        }

        return $statement->fetchColumn() !== false;
    }

    private function formatValue(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_scalar($value) || $value instanceof \Stringable) {
            return (string) $value;
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}