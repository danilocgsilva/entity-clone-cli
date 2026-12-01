<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli\Command;

use Danilocgsilva\EntityClone\Domain;
use Danilocgsilva\EntityCloneCli\Helpers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:get-entry',
    description: 'Get an entry from a database table by ID.'
)]
class GetEntryCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('connection-id', 'c', InputOption::VALUE_REQUIRED, 'Database connection ID')
            ->addOption('database-name', 'd', InputOption::VALUE_REQUIRED, 'Database name')
            ->addOption('table-name', 't', InputOption::VALUE_REQUIRED, 'Table name')
            ->addOption('entry-id', 'i', InputOption::VALUE_REQUIRED, 'Entry ID')
            ->addOption(
                'foreign-keys-only',
                null,
                InputOption::VALUE_NONE,
                'Display only foreign-key fields'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Database Entry');

        try {
            $entityManager = $this->createEntityManager();
            $connectionId = $this->askConnectionId($input, $io, $entityManager);
            if (!$connectionId) {
                return Command::FAILURE;
            }

            $pdo = $this->getPdoFromDatabaseAccessId($connectionId, $entityManager);
            $databaseName = $this->askDatabaseName($input, $io, $pdo);
            if (!$databaseName) {
                return Command::FAILURE;
            }

            $tableName = $this->askTableName($input, $io, $pdo, $databaseName);
            if (!$tableName) {
                return Command::FAILURE;
            }

            $entryId = $this->requireOption($input, $io, 'entry-id', 'Please enter the entry ID');
            $validatedEntryId = $entryId === null ? false : filter_var($entryId, FILTER_VALIDATE_INT);
            if ($validatedEntryId === false || $validatedEntryId < 1) {
                $io->error('Entry ID must be a positive integer.');
                return Command::FAILURE;
            }

            $entry = $this->getEntry(
                $pdo,
                $connectionId,
                $databaseName,
                $tableName,
                $validatedEntryId,
                $entityManager
            );
            $properties = get_object_vars($entry);

            $foreignKeysOnly = (bool) $input->getOption('foreign-keys-only');
            if (!$input->hasParameterOption('--foreign-keys-only')) {
                $foreignKeysOnly = $io->confirm('Display only foreign-key fields?', false);
            }

            $foreignKeys = $this->getTableForeignKeys($pdo, $databaseName, $tableName);
            $foreignKeyTables = [];
            foreach ($foreignKeys as $foreignKey) {
                $referencedDatabase = $foreignKey['referenced_database_name'] ?? $databaseName;
                $referencedTable = $foreignKey['referenced_table_name'];
                if ($referencedDatabase !== $databaseName) {
                    $referencedTable = $referencedDatabase . '.' . $referencedTable;
                }
                $foreignKeyTables[$foreignKey['column_name']][] = $referencedTable;
            }

            if ($foreignKeysOnly) {
                $foreignKeyFields = array_keys($foreignKeyTables);
                $properties = array_intersect_key($properties, array_flip($foreignKeyFields));

                if (empty($properties)) {
                    $io->info("No foreign-key fields found for table '{$tableName}' in database '{$databaseName}'.");
                    $this->writeReplayCommand(
                        $io,
                        $connectionId,
                        $databaseName,
                        $tableName,
                        $validatedEntryId,
                        $foreignKeysOnly
                    );
                    return Command::SUCCESS;
                }
            }

            if (empty($properties)) {
                $io->info('The entry has no fields to display.');
                $this->writeReplayCommand(
                    $io,
                    $connectionId,
                    $databaseName,
                    $tableName,
                    $validatedEntryId,
                    $foreignKeysOnly
                );
                return Command::SUCCESS;
            }

            $rows = [];
            foreach ($properties as $field => $value) {
                $referencedTables = array_unique($foreignKeyTables[$field] ?? []);
                $rows[] = [
                    $field,
                    $this->formatValue($value),
                    implode(', ', $referencedTables),
                ];
            }

            $io->table(['Field', 'Value', 'Referenced Table'], $rows);
            $this->writeReplayCommand(
                $io,
                $connectionId,
                $databaseName,
                $tableName,
                $validatedEntryId,
                $foreignKeysOnly
            );
        } catch (\Exception $e) {
            $io->error('Error retrieving database entry: ' . $e->getMessage());
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function writeReplayCommand(
        SymfonyStyle $io,
        int $connectionId,
        string $databaseName,
        string $tableName,
        int $entryId,
        bool $foreignKeysOnly
    ): void {
        $command = sprintf(
            'php bin/console app:get-entry --connection-id=%s --database-name=%s --table-name=%s --entry-id=%s',
            escapeshellarg((string) $connectionId),
            escapeshellarg($databaseName),
            escapeshellarg($tableName),
            escapeshellarg((string) $entryId)
        );
        if ($foreignKeysOnly) {
            $command .= ' --foreign-keys-only';
        }
        $command .= ' --no-interaction';

        $io->section('To repeat this command, run:');
        $io->writeln($command);
    }

    protected function getPdoFromDatabaseAccessId(
        int $connectionId,
        EntityManagerInterface $entityManager
    ): \PDO {
        return Helpers::createPdoFromDatabaseAccessId($connectionId, $entityManager);
    }

    protected function getEntry(
        \PDO $pdo,
        int $connectionId,
        string $databaseName,
        string $tableName,
        int $entryId,
        EntityManagerInterface $entityManager
    ): object {
        return (new Domain($pdo))->getEntryFromDatabaseAccessId(
            $connectionId,
            $databaseName,
            $tableName,
            $entryId,
            $entityManager
        );
    }

    protected function getTableForeignKeys(\PDO $pdo, string $databaseName, string $tableName): array
    {
        return (new Domain($pdo))->getTableForeignKeys($databaseName, $tableName);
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
