<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli\Command\DataCollectors;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Danilocgsilva\EntityClone\Domain;
use Doctrine\ORM\EntityManagerInterface;
use Danilocgsilva\EntityCloneCli\Helpers;

class CloneRecordDataCollector extends BaseDataCollector
{
    private array $collectedData = [];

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

            if (
                !$this->input->getOption('source-connection-id')
                || !$this->input->getOption('target-connection-id')
            ) {
                $this->listConnections($connections);
            }

            $sourceConnection = $this->selectConnection(
                'source-connection-id',
                'Select the source connection number:',
                $connections
            );
            if (!$sourceConnection) return null;
            $this->collectedData['sourceConnectionId'] = $sourceConnection->getId();

            $targetConnection = $this->selectConnection(
                'target-connection-id',
                'Select the target connection number:',
                $connections
            );
            if (!$targetConnection) return null;
            $this->collectedData['targetConnectionId'] = $targetConnection->getId();

            $sourceDatabaseName = $this->selectDatabase(
                'source-database-name',
                'Select the source database number or enter the database name:',
                $sourceConnection
            );
            if (!$sourceDatabaseName) return null;
            $this->collectedData['sourceDatabaseName'] = $sourceDatabaseName;

            $tableName = $this->selectTable(
                'table-name',
                'Select the table number or enter the table name to clone a record from:',
                $sourceConnection,
                $sourceDatabaseName
            );
            if (!$tableName) return null;
            $this->collectedData['tableName'] = $tableName;

            $requestedRecordId = $this->requireOption('record-id', 'Enter ID of the record to clone');
            if ($requestedRecordId !== null) {
                $this->collectedData['recordId'] = $requestedRecordId;
            }
            $recordId = (int) $requestedRecordId;
            if (!$recordId) return null;

            $data = [
                'sourceDatabaseName' => $sourceDatabaseName,
                'tableName' => $tableName,
                'recordId' => $recordId,
                'sourceConnectionId' => $sourceConnection->getId(),
                'targetConnectionId' => $targetConnection->getId()
            ];
            $this->collectedData['recordId'] = $recordId;

            return $data;
        } catch (\Exception $e) {
            $this->io->error('Error collecting clone record data: ' . $e->getMessage());
            return null;
        }
    }

    public function getCollectedData(): array
    {
        return $this->collectedData;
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

        $this->io->section(
            "Available databases on the source connection '{$connection->getName()}' (ID {$connection->getId()}):"
        );
        $this->io->table(
            ['Number', 'Database'],
            array_map(
                fn(string $database, int $index): array => [$index + 1, $database],
                $databases,
                array_keys($databases)
            )
        );

        return $this->selectListedValue($question, $databases, 'Invalid database selection.');
    }

    private function selectTable(
        string $option,
        string $question,
        DatabaseAccess $sourceConnection,
        string $databaseName
    ): ?string {
        $tableName = $this->input->getOption($option);
        if ($tableName) {
            return $tableName;
        }

        $tables = $this->listTables(
            $this->createPdoFromDatabaseConnectionEntity($sourceConnection),
            $databaseName
        );
        sort($tables);

        if (empty($tables)) {
            $this->io->error("No tables found in database '{$databaseName}'.");
            return null;
        }

        $this->io->section(
            "Available tables in source database '{$databaseName}' on connection '{$sourceConnection->getName()}':"
        );
        $this->io->table(
            ['Number', 'Table'],
            array_map(
                fn(string $table, int $index): array => [$index + 1, $table],
                $tables,
                array_keys($tables)
            )
        );

        return $this->selectListedValue($question, $tables, 'Invalid table selection.');
    }

    private function selectListedValue(string $question, array $values, string $errorMessage): ?string
    {
        $selection = trim((string) $this->io->ask($question));
        if (in_array($selection, $values, true)) {
            return $selection;
        }

        if (!ctype_digit($selection)) {
            $this->io->error($errorMessage);
            return null;
        }

        $pick = (int) $selection;
        if ($pick < 1 || $pick > count($values)) {
            $this->io->error($errorMessage);
            return null;
        }

        return $values[$pick - 1];
    }

    protected function createPdoFromDatabaseConnectionEntity(DatabaseAccess $dbAccess): \PDO
    {
        return Helpers::createPdoFromDatabaseConnectionEntity($dbAccess);
    }

    protected function listDatabases(\PDO $pdo, bool $excludeSystem): array
    {
        return (new Domain($pdo))->listDatabases($excludeSystem);
    }

    protected function listTables(\PDO $pdo, string $databaseName): array
    {
        return (new Domain($pdo))->listTables($databaseName);
    }
}
