<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Danilocgsilva\EntityCloneCli\Command\ListTablesCommand;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class ListTablesCommandTest extends TestCase
{
    public function testExecuteSelectsConnectionByNumber(): void
    {
        $connections = $this->createConnections();
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findAll')->willReturn($connections);
        $entityManager->method('getRepository')->with(DatabaseAccess::class)->willReturn($repository);

        $command = $this->createCommand($entityManager, $this->createMock(\PDO::class));
        $tester = new CommandTester($command);
        $tester->setInputs(['2', '2']);
        $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(22, $command->selectedConnectionId);
        $this->assertSame('archive_db', $command->selectedDatabaseName);
        $this->assertStringContainsString('Primary database', $tester->getDisplay());
        $this->assertStringContainsString('Replica database', $tester->getDisplay());
        $this->assertStringContainsString('app_db', $tester->getDisplay());
        $this->assertStringContainsString('archive_db', $tester->getDisplay());
        $this->assertStringContainsString('accounts', $tester->getDisplay());
        $this->assertStringContainsString('users', $tester->getDisplay());
    }

    public function testExecuteFailsForInvalidConnectionNumber(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findAll')->willReturn($this->createConnections());
        $entityManager->method('getRepository')->with(DatabaseAccess::class)->willReturn($repository);

        $tester = new CommandTester(
            $this->createCommand($entityManager, $this->createMock(\PDO::class))
        );
        $tester->setInputs(['3']);
        $tester->execute(['--database-name' => 'app_db']);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Invalid connection selection.', $tester->getDisplay());
    }

    public function testExecuteFailsForInvalidDatabaseNumber(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findAll')->willReturn($this->createConnections());
        $entityManager->method('getRepository')->with(DatabaseAccess::class)->willReturn($repository);

        $tester = new CommandTester(
            $this->createCommand($entityManager, $this->createMock(\PDO::class))
        );
        $tester->setInputs(['2', '3']);
        $tester->execute([]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Invalid database selection.', $tester->getDisplay());
    }

    /**
     * @return DatabaseAccess[]
     */
    private function createConnections(): array
    {
        $primary = new DatabaseAccess();
        $primary->setId(11);
        $primary->setName('Primary database');
        $primary->setHost('localhost');
        $primary->setUser('app');
        $primary->setDatabaseName('primary');
        $primary->setPort(3306);

        $replica = new DatabaseAccess();
        $replica->setId(22);
        $replica->setName('Replica database');
        $replica->setHost('localhost');
        $replica->setUser('app');
        $replica->setDatabaseName('replica');
        $replica->setPort(3306);

        return [$primary, $replica];
    }

    private function createCommand(EntityManagerInterface $entityManager, \PDO $pdo): ListTablesCommand
    {
        return new class($entityManager, $pdo) extends ListTablesCommand {
            public ?int $selectedConnectionId = null;
            public ?string $selectedDatabaseName = null;

            public function __construct(
                private EntityManagerInterface $entityManager,
                private \PDO $pdo
            )
            {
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
                $this->selectedConnectionId = $connectionId;
                return $this->pdo;
            }

            protected function listTables(\PDO $pdo, string $databaseName): array
            {
                $this->selectedDatabaseName = $databaseName;
                return ['users', 'accounts'];
            }

            protected function listDatabases(\PDO $pdo, bool $excludeSystem): array
            {
                return ['app_db', 'archive_db'];
            }
        };
    }
}
