<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli\Command\DataCollectors;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Doctrine\ORM\EntityManagerInterface;
use Danilocgsilva\EntityCloneCli\Helpers;
use PDO;

class CloneRecordDataCollector extends BaseDataCollector
{
    public function collect(): ?array
    {
        try {
            $connections = $this->entityManager
                ->getRepository(DatabaseAccess::class)
                ->findAll();

            if (empty($connections)) {
                $this->io->error('No database connections registered.');
                return null;
            }

            $this->listConnections($connections);

            $sourceConnection = $this->selectConnection(
                'source-connection-id',
                'Select the source connection number:',
                $connections
            );
            if (!$sourceConnection) return null;

            $targetConnection = $this->selectConnection(
                'target-connection-id',
                'Select the target connection number:',
                $connections
            );
            if (!$targetConnection) return null;

            $sourceDatabaseName = $this->selectDatabase(
                'source-database-name',
                'Select the source database number:',
                $sourceConnection
            );
            if (!$sourceDatabaseName) return null;

            $targetDatabaseName = $this->selectDatabase(
                'target-database-name',
                'Select the target database number:',
                $targetConnection
            );
            if (!$targetDatabaseName) return null;

            $tableName = $this->requireOption('table-name', 'Enter table name to clone record from');
            if (!$tableName) return null;

            $recordId = (int) $this->requireOption('record-id', 'Enter ID of the record to clone');
            if (!$recordId) return null;

            return [
                'sourceDatabaseName' => $sourceDatabaseName,
                'targetDatabaseName' => $targetDatabaseName,
                'tableName' => $tableName,
                'recordId' => $recordId,
                'sourceConnectionId' => $sourceConnection->getId(),
                'targetConnectionId' => $targetConnection->getId()
            ];
        } catch (\Exception $e) {
            $this->io->error('Error collecting clone record data: ' . $e->getMessage());
            return null;
        }
    }

    private function selectConnection(
        string $option,
        string $question,
        array $connections
    ): ?DatabaseAccess {
        $providedId = (int) $this->input->getOption($option);
        if ($providedId) {
            foreach ($connections as $connection) {
                if ($connection->getId() === $providedId) {
                    return $connection;
                }
            }

            $this->io->error("Connection ID {$providedId} not found.");
            return null;
        }

        $pick = (int) $this->io->ask($question);
        if ($pick < 1 || $pick > count($connections)) {
            $this->io->error('Invalid connection selection.');
            return null;
        }

        return $connections[$pick - 1];
    }

    private function listConnections(array $connections): void
    {
        $this->io->table(
            ['Number', 'ID', 'Name', 'Host', 'User', 'Database', 'Port'],
            array_map(
                fn(DatabaseAccess $connection, int $index): array => [
                    $index + 1,
                    $connection->getId(),
                    $connection->getName(),
                    $connection->getHost(),
                    $connection->getUser(),
                    $connection->getDatabaseName(),
                    $connection->getPort(),
                ],
                $connections,
                array_keys($connections)
            )
        );
    }

    private function selectDatabase(
        string $option,
        string $question,
        DatabaseAccess $connection
    ): ?string {
        $databaseName = $this->input->getOption($option);
        if ($databaseName) {
            return $databaseName;
        }

        $databases = $this->listDatabases(
            $this->createPdoFromDatabaseConnectionEntity($connection),
            true
        );
        sort($databases);

        if (empty($databases)) {
            $this->io->error("No databases found for connection {$connection->getId()}.");
            return null;
        }

        $this->io->table(
            ['Number', 'Database'],
            array_map(
                fn(string $database, int $index): array => [$index + 1, $database],
                $databases,
                array_keys($databases)
            )
        );

        $pick = (int) $this->io->ask($question);
        if ($pick < 1 || $pick > count($databases)) {
            $this->io->error('Invalid database selection.');
            return null;
        }

        return $databases[$pick - 1];
    }

    protected function createPdoFromDatabaseConnectionEntity(DatabaseAccess $dbAccess): \PDO
    {
        return \Danilocgsilva\EntityClone\Domain::createPdoFromDatabaseConnectionEntity($dbAccess);
    }

    protected function listDatabases(\PDO $pdo, bool $excludeSystem): array
    {
        return \Danilocgsilva\EntityClone\Domain::listDatabases($pdo, $excludeSystem);
    }
}
