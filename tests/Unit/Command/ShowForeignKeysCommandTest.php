<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli\Tests\Unit\Command;

use Danilocgsilva\EntityCloneCli\Command\ShowForeignKeysCommand;
use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class ShowForeignKeysCommandTest extends TestCase
{
    public function testListsConnectionsBeforePromptingForConnectionId(): void
    {
        $connection = new DatabaseAccess();
        $connection->setId(17);
        $connection->setName('Available connection');

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findAll')->willReturn([$connection]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')
            ->with(DatabaseAccess::class)
            ->willReturn($repository);

        $command = new class($entityManager) extends ShowForeignKeysCommand {
            public function __construct(private EntityManagerInterface $entityManager)
            {
                parent::__construct();
            }

            protected function createEntityManager(): EntityManagerInterface
            {
                return $this->entityManager;
            }
        };
        $tester = new CommandTester($command);
        $tester->setInputs(['']);

        $tester->execute([]);

        $output = $tester->getDisplay();
        $connectionsPosition = strpos($output, 'Available connection');
        $promptPosition = strpos($output, 'Please enter the connection ID:');

        $this->assertNotFalse($connectionsPosition);
        $this->assertNotFalse($promptPosition);
        $this->assertLessThan($promptPosition, $connectionsPosition);
    }
}
