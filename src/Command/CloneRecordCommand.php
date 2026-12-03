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
use Danilocgsilva\EntityCloneCli\Helpers;
use Danilocgsilva\EntityCloneCli\Command\DataCollectors\CloneRecordDataCollector;
use Danilocgsilva\EntityCloneCli\DatabaseConnectionLister;
use Danilocgsilva\EntityClone\Exceptions\ForeignKeyConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use PDO;
use InvalidArgumentException;

#[AsCommand(
    name: 'app:clone-record',
    description: 'Copy a record from one table to another database.'
)]
class CloneRecordCommand extends BaseCommand
{
    private DatabaseConnectionLister $connectionLister;
    private ?EntityManagerInterface $entityManager;

    public function __construct(DatabaseConnectionLister $connectionLister, ?EntityManagerInterface $entityManager = null)
    {
        $this->connectionLister = $connectionLister;
        $this->entityManager = $entityManager;
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'source-connection-id',
                's',
                InputOption::VALUE_REQUIRED,
                'Source database connection ID'
            )
            ->addOption(
                'target-connection-id',
                'g',
                InputOption::VALUE_REQUIRED,
                'Target database connection ID'
            )
            ->addOption(
                'source-database-name',
                'sd',
                InputOption::VALUE_REQUIRED,
                'Source database name'
            )
            ->addOption(
                'table-name',
                't',
                InputOption::VALUE_REQUIRED,
                'Table name to clone record from'
            )
            ->addOption(
                'record-id',
                'i',
                InputOption::VALUE_REQUIRED,
                'ID of the record to clone'
            )
            ->addOption(
                'clone-id',
                null,
                InputOption::VALUE_NONE,
                'Copy the source record ID to the target table'
            )
            ->addOption(
                'disable-foreign-keys',
                null,
                InputOption::VALUE_NONE,
                'Disable foreign-key checks while cloning the record'
            )
            ->addOption(
                'field-values',
                null,
                InputOption::VALUE_REQUIRED,
                'Override cloned field values as field:value pairs separated by commas'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Clone Database Record');
        $sourcePdo = null;
        $targetPdo = null;
        $dataCollector = null;
        $sourceDatabaseName = $input->getOption('source-database-name');
        $tableName = $input->getOption('table-name');
        $recordId = $input->getOption('record-id');
        $sourceConnectionId = $input->getOption('source-connection-id');
        $targetConnectionId = $input->getOption('target-connection-id');
        $fieldValuesOption = $input->getOption('field-values');
        $cloneId = (bool) $input->getOption('clone-id');
        $disableForeignKeys = (bool) $input->getOption('disable-foreign-keys');

        try {
            $em = $this->entityManager ?? Helpers::createEntityManager();
            $dataCollector = $this->makeDataCollector($input, $io, $em);
            $data = $dataCollector->collect();
            
            if (!$data) {
                return Command::FAILURE;
            }

            [
                $sourceDatabaseName,
                $tableName,
                $recordId,
                $sourceConnectionId,
                $targetConnectionId
            ] = [
                $data['sourceDatabaseName'],
                $data['tableName'],
                $data['recordId'],
                $data['sourceConnectionId'],
                $data['targetConnectionId']
            ];

            if ($fieldValuesOption === null) {
                $fieldValuesOption = $io->ask(
                    'Enter field values (field:value pairs), or leave blank to keep source values',
                    ''
                );
            }

            $fieldValuesOption = $fieldValuesOption === null ? null : trim((string) $fieldValuesOption);
            if ($fieldValuesOption === '') {
                $fieldValuesOption = null;
            }
            $fieldValues = $this->parseFieldValues($fieldValuesOption);

            if (!$input->hasParameterOption('--clone-id')) {
                $cloneId = $io->confirm('Clone the entry ID to the target table?', false);
            }

            if (!$input->hasParameterOption('--disable-foreign-keys')) {
                $disableForeignKeys = $io->confirm(
                    'Disable foreign-key checks while cloning the record?',
                    false
                );
            }

            $sourcePdo = $this->getPdoFromDatabaseAccessId($sourceConnectionId, $em);
            $targetPdo = $this->getPdoFromDatabaseAccessId($targetConnectionId, $em);

            $sourceDatabases = $this->listDatabases($sourcePdo, true);
            if (!in_array($sourceDatabaseName, $sourceDatabases)) {
                $io->error("Source database '{$sourceDatabaseName}' not found");
                return Command::FAILURE;
            }

            $targetDatabases = $this->listDatabases($targetPdo, true);
            if (!in_array($sourceDatabaseName, $targetDatabases)) {
                $io->error("Database '{$sourceDatabaseName}' not found in target connection");
                return Command::FAILURE;
            }

            $sourceTables = $this->listTables($sourcePdo, $sourceDatabaseName);
            if (!in_array($tableName, $sourceTables)) {
                $io->error("Table '{$tableName}' not found in database '{$sourceDatabaseName}'");
                return Command::FAILURE;
            }

            $targetTables = $this->listTables($targetPdo, $sourceDatabaseName);
            if (!in_array($tableName, $targetTables)) {
                $io->error("Table '{$tableName}' not found in target database '{$sourceDatabaseName}'");
                return Command::FAILURE;
            }

            $warning = $this->cloneRecordSecure(
                $sourcePdo,
                $targetPdo,
                $tableName,
                $recordId,
                $cloneId,
                $fieldValues,
                $disableForeignKeys
            );

            if ($warning !== '') {
                $io->warning($warning);
            }

            $io->success("Record with ID {$recordId} cloned successfully from table '{$tableName}'");
            return Command::SUCCESS;

        } catch (ForeignKeyConstraintViolationException $e) {
            $io->error('Error cloning record: ' . $e->getMessage());
            if ($sourcePdo instanceof PDO
                && $targetPdo instanceof PDO
                && isset($sourceDatabaseName, $tableName, $recordId)
            ) {
                $io->writeln("Check the values of required reference keys. You might need to copy related entries before importing this entry.");
                $this->displayForeignKeyValues(
                    $io,
                    $sourcePdo,
                    $targetPdo,
                    $sourceDatabaseName,
                    $tableName,
                    $recordId
                );
            }
            return Command::FAILURE;
        } catch (Exception $e) {
            $io->error('Error cloning record: ' . $e->getMessage());
            return Command::FAILURE;
        } finally {
            if ($dataCollector instanceof CloneRecordDataCollector) {
                $collectedData = $dataCollector->getCollectedData();
                $sourceDatabaseName ??= $collectedData['sourceDatabaseName'] ?? null;
                $tableName ??= $collectedData['tableName'] ?? null;
                $recordId ??= $collectedData['recordId'] ?? null;
                $sourceConnectionId ??= $collectedData['sourceConnectionId'] ?? null;
                $targetConnectionId ??= $collectedData['targetConnectionId'] ?? null;
            }

            $this->writeReplayCommand(
                $io,
                $sourceDatabaseName,
                $tableName,
                $recordId,
                $sourceConnectionId,
                $targetConnectionId,
                $cloneId,
                $disableForeignKeys,
                $fieldValuesOption
            );
        }
    }

    private function writeReplayCommand(
        SymfonyStyle $io,
        ?string $sourceDatabaseName,
        ?string $tableName,
        string|int|null $recordId,
        string|int|null $sourceConnectionId,
        string|int|null $targetConnectionId,
        bool $cloneId,
        bool $disableForeignKeys,
        ?string $fieldValues
    ): void {
        $command = 'php bin/console app:clone-record';
        foreach ([
            'source-connection-id' => $sourceConnectionId,
            'target-connection-id' => $targetConnectionId,
            'source-database-name' => $sourceDatabaseName,
            'table-name' => $tableName,
            'record-id' => $recordId,
        ] as $option => $value) {
            if ($value !== null && $value !== '') {
                $command .= sprintf(' --%s=%s', $option, escapeshellarg((string) $value));
            }
        }
        if ($cloneId) {
            $command .= ' --clone-id';
        }
        if ($disableForeignKeys) {
            $command .= ' --disable-foreign-keys';
        }
        if ($fieldValues !== null) {
            $command .= ' --field-values=' . escapeshellarg($fieldValues);
        }
        $command .= ' --no-interaction';

        $io->section('To repeat this command, run:');
        $io->writeln($command);
    }

    protected function makeDataCollector(InputInterface $input, SymfonyStyle $io, EntityManagerInterface $em): CloneRecordDataCollector
    {
        return new CloneRecordDataCollector($input, $io, $em);
    }

    protected function getPdoFromDatabaseAccessId(int $id, EntityManagerInterface $em): PDO
    {
        return Helpers::createPdoFromDatabaseAccessId($id, $em);
    }

    protected function listDatabases(PDO $pdo, bool $excludeSystem): array
    {
        return (new Domain($pdo))->listDatabases($excludeSystem);
    }

    protected function listTables(PDO $pdo, string $database): array
    {
        return (new Domain($pdo))->listTables($database);
    }

    private function parseFieldValues(?string $fieldValues): array
    {
        if ($fieldValues === null || trim($fieldValues) === '') {
            return [];
        }

        $values = [];
        foreach (explode(',', $fieldValues) as $pair) {
            $separator = strpos($pair, ':');
            if ($separator === false) {
                throw new InvalidArgumentException(
                    "Invalid field value '{$pair}'. Expected comma-separated field:value pairs."
                );
            }

            $field = trim(substr($pair, 0, $separator));
            $value = trim(substr($pair, $separator + 1));
            if ($field === '') {
                throw new InvalidArgumentException('Field names in --field-values cannot be empty.');
            }
            if (array_key_exists($field, $values)) {
                throw new InvalidArgumentException("Field '{$field}' is specified more than once in --field-values.");
            }

            $values[$field] = $value;
        }

        return $values;
    }

    protected function getEntry(PDO $pdo, string $database, string $table, int $id): array
    {
        $quotedDatabase = str_replace('`', '``', $database);
        $quotedTable = str_replace('`', '``', $table);
        $statement = $pdo->prepare(
            "SELECT * FROM `{$quotedDatabase}`.`{$quotedTable}` WHERE `id` = :id LIMIT 1"
        );
        $statement->execute([':id' => $id]);
        $record = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($record) ? $record : [];
    }

    protected function getTableForeignKeys(PDO $pdo, string $database, string $table): array
    {
        return (new Domain($pdo))->getTableForeignKeys($database, $table);
    }

    private function displayForeignKeyValues(
        SymfonyStyle $io,
        PDO $sourcePdo,
        PDO $targetPdo,
        string $database,
        string $table,
        int $id
    ): void {
        try {
            $record = $this->getEntry($sourcePdo, $database, $table, $id);
            $foreignKeys = $this->getTableForeignKeys($targetPdo, $database, $table);
            $foreignKeyTables = [];

            foreach ($foreignKeys as $foreignKey) {
                $referencedDatabase = $foreignKey['referenced_database_name'] ?? $database;
                $referencedTable = $foreignKey['referenced_table_name'];
                if ($referencedDatabase !== $database) {
                    $referencedTable = $referencedDatabase . '.' . $referencedTable;
                }
                $foreignKeyTables[$foreignKey['column_name']][] = $referencedTable;
            }

            $foreignKeyValues = array_intersect_key($record, array_flip(array_keys($foreignKeyTables)));
            if ($foreignKeyValues === []) {
                $io->info("No foreign-key values found for table '{$table}' in database '{$database}'.");
                return;
            }

            $rows = [];
            foreach ($foreignKeyValues as $field => $value) {
                $rows[] = [
                    $field,
                    $this->formatValue($value),
                    implode(', ', array_unique($foreignKeyTables[$field]))
                ];
            }

            $io->table(['Field', 'Value', 'Referenced Table'], $rows);
        } catch (\Throwable $e) {
            $io->warning('Unable to retrieve foreign-key values: ' . $e->getMessage());
        }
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

    protected function cloneRecordSecure(
        PDO $source,
        PDO $target,
        string $table,
        string|int $id,
        bool $cloneId = false,
        array $fieldValues = [],
        bool $disableForeignKeys = false
    ): string
    {
        return (new Domain($source))->cloneRecordSecure(
            new Domain($target),
            $table,
            (int) $id,
            $cloneId,
            $fieldValues,
            $disableForeignKeys
        );
    }
}
