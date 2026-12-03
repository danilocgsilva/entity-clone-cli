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
use Exception;
use Danilocgsilva\EntityClone\Exceptions\MissingTargetDatabase;
use Danilocgsilva\EntityClone\Exceptions\TargetTableAlreadyExists;
use Danilocgsilva\EntityCloneCli\Helpers;

#[AsCommand(
    name: 'app:table:create-from-source',
    description: 'Create a table in target database from source database structure'
)]
class CreateTableFromSourceCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('source-connection', 's', InputOption::VALUE_OPTIONAL, 'Source connection ID')
            ->addOption('target-connection', 't', InputOption::VALUE_OPTIONAL, 'Target connection ID')
            ->addOption('database-name', 'd', InputOption::VALUE_OPTIONAL, 'Database name')
            ->addOption('table-name', null, InputOption::VALUE_OPTIONAL, 'Table name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Create Table from Source Database');

        try {
            $entityManager = Helpers::createEntityManager();
            $connections = $entityManager->getRepository(DatabaseAccess::class)->findAll();

            if (empty($connections)) {
                $io->error('No database connections registered.');
                return Command::FAILURE;
            }

            if (
                !$input->getOption('source-connection')
                || !$input->getOption('target-connection')
            ) {
                $this->listConnections($io, $connections);
            }

            $sourceConnection = $this->selectConnection(
                $input,
                $io,
                'source-connection',
                'Select the source connection number:',
                $connections
            );
            if (!$sourceConnection) return Command::FAILURE;

            $targetConnection = $this->selectConnection(
                $input,
                $io,
                'target-connection',
                'Select the target connection number:',
                $connections
            );
            if (!$targetConnection) return Command::FAILURE;

            $sourcePdo = Helpers::createPdoFromDatabaseConnectionEntity($sourceConnection);
            $databaseName = $this->askDatabaseName($input, $io, $sourcePdo);
            if (!$databaseName) return Command::FAILURE;

            $tableName = $this->askTableName($input, $io, $sourcePdo, $databaseName);
            if (!$tableName) return Command::FAILURE;

            $sourcePdo->exec("USE `{$databaseName}`");
            $sourceDomain = new Domain($sourcePdo);
            $targetDomain = Helpers::createDomainFromDatabaseConnectionEntity($targetConnection);
            $sourceDomain->createTableFromSource($targetDomain, $databaseName, $tableName);

            $io->success("Table '{$tableName}' successfully created in database '{$databaseName}' from source connection");
            return Command::SUCCESS;
        } catch (TargetTableAlreadyExists $e) {
            $io->warning("Table '{$tableName}' already exists in database '{$databaseName}'. No action taken.");
            return Command::SUCCESS;
        } catch (MissingTargetDatabase $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        } catch (Exception $e) {
            $io->error("Error creating table: " . $e->getMessage());
            return Command::FAILURE;
        }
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

    private function selectConnection(
        InputInterface $input,
        SymfonyStyle $io,
        string $option,
        string $question,
        array $connections
    ): ?DatabaseAccess {
        $providedId = $input->getOption($option);
        if ($providedId !== null && $providedId !== '') {
            foreach ($connections as $connection) {
                if ((string) $connection->getId() === (string) $providedId) {
                    return $connection;
                }
            }

            $io->error("Connection ID {$providedId} not found.");
            return null;
        }

        $selection = trim((string) $io->ask($question));
        if (!ctype_digit($selection)) {
            $io->error('Invalid connection selection.');
            return null;
        }

        $pick = (int) $selection;
        if ($pick < 1 || $pick > count($connections)) {
            $io->error('Invalid connection selection.');
            return null;
        }

        return $connections[$pick - 1];
    }
}
