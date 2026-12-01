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
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use PDO;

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
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Clone Database Record');

        try {
            $em = $this->entityManager ?? Helpers::createEntityManager();
            $dataCollector = $this->makeDataCollector($input, $io, $em);
            $data = $dataCollector->collect();
            
            if (!$data) {
                return Command::FAILURE;
            }

            [$sourceDatabaseName, $tableName, $recordId, $sourceConnectionId, $targetConnectionId] = [
                $data['sourceDatabaseName'],
                $data['tableName'],
                $data['recordId'],
                $data['sourceConnectionId'],
                $data['targetConnectionId']
            ];

            $this->writeReplayCommand(
                $io,
                $sourceDatabaseName,
                $tableName,
                $recordId,
                $sourceConnectionId,
                $targetConnectionId
            );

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

            $warning = $this->cloneRecordSecure($sourcePdo, $targetPdo, $tableName, $recordId);

            if ($warning !== '') {
                $io->warning($warning);
            }

            $io->success("Record with ID {$recordId} cloned successfully from table '{$tableName}'");
            return Command::SUCCESS;

        } catch (Exception $e) {
            $io->error('Error cloning record: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }

    private function writeReplayCommand(
        SymfonyStyle $io,
        string $sourceDatabaseName,
        string $tableName,
        int $recordId,
        int $sourceConnectionId,
        int $targetConnectionId
    ): void {
        $command = sprintf(
            'php bin/console app:clone-record --source-connection-id=%s --target-connection-id=%s '
            . '--source-database-name=%s --table-name=%s --record-id=%s --no-interaction',
            escapeshellarg((string) $sourceConnectionId),
            escapeshellarg((string) $targetConnectionId),
            escapeshellarg($sourceDatabaseName),
            escapeshellarg($tableName),
            escapeshellarg((string) $recordId)
        );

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

    protected function cloneRecordSecure(PDO $source, PDO $target, string $table, string|int $id): string
    {
        return (new Domain($source))->cloneRecordSecure(new Domain($target), $table, (int) $id);
    }
}
