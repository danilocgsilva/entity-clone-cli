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
use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Danilocgsilva\EntityCloneCli\Helpers;
use Doctrine\ORM\EntityManagerInterface;

#[AsCommand(
    name: 'anatomy:list-tables',
    description: 'List all tables from a database.'
)]
class ListTablesCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addOption(
                'connection-id',
                'c',
                InputOption::VALUE_REQUIRED,
                'Database connection ID'
            )
            ->addOption(
                'database-name',
                'd',
                InputOption::VALUE_REQUIRED,
                'Database name to list tables from'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Database Tables List');

        try {
            $entityManager = $this->createEntityManager();
            $connections = $entityManager
                ->getRepository(DatabaseAccess::class)
                ->findAll();

            if (empty($connections)) {
                $io->error('No database connections registered.');
                return Command::FAILURE;
            }

            $this->listConnections($io, $connections);
            $connectionId = $this->selectConnectionId($input, $io, $connections);
            if (!$connectionId) return Command::FAILURE;

            $pdo = $this->getPdoFromDatabaseAccessId($connectionId, $entityManager);
            $databaseName = $this->selectDatabaseName($input, $io, $pdo, $connectionId);
            if (!$databaseName) return Command::FAILURE;

            $tables = $this->listTables($pdo, $databaseName);

            if (empty($tables)) {
                $io->info("No tables found in database '{$databaseName}' for connection {$connectionId}.");
                return Command::SUCCESS;
            }

            sort($tables);

            $io->listing($tables);

        } catch (\Exception $e) {
            $io->error('Error retrieving database tables: ' . $e->getMessage());
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function listConnections(SymfonyStyle $io, array $connections): void
    {
        $io->table(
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

    private function selectConnectionId(
        InputInterface $input,
        SymfonyStyle $io,
        array $connections
    ): ?int {
        $providedId = $input->getOption('connection-id');
        if ($providedId !== null && $providedId !== '') {
            foreach ($connections as $connection) {
                if ((string) $connection->getId() === (string) $providedId) {
                    return $connection->getId();
                }
            }

            $io->error("Connection ID {$providedId} not found.");
            return null;
        }

        $pick = (int) $io->ask('Please enter the connection number:');
        if ($pick < 1 || $pick > count($connections)) {
            $io->error('Invalid connection selection.');
            return null;
        }

        return $connections[$pick - 1]->getId();
    }

    private function selectDatabaseName(
        InputInterface $input,
        SymfonyStyle $io,
        \PDO $pdo,
        int $connectionId
    ): ?string {
        $providedName = $input->getOption('database-name');
        if ($providedName !== null && $providedName !== '') {
            return $providedName;
        }

        $databases = $this->listDatabases($pdo, true);
        sort($databases);

        if (empty($databases)) {
            $io->error("No databases found for connection {$connectionId}.");
            return null;
        }

        $io->table(
            ['Number', 'Database'],
            array_map(
                fn(string $database, int $index): array => [$index + 1, $database],
                $databases,
                array_keys($databases)
            )
        );

        $pick = (int) $io->ask('Please enter the database number:');
        if ($pick < 1 || $pick > count($databases)) {
            $io->error('Invalid database selection.');
            return null;
        }

        return $databases[$pick - 1];
    }

    protected function getPdoFromDatabaseAccessId(
        int $connectionId,
        EntityManagerInterface $entityManager
    ): \PDO {
        return Helpers::createPdoFromDatabaseAccessId($connectionId, $entityManager);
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
