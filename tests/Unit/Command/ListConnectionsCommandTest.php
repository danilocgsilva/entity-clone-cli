<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Danilocgsilva\EntityCloneCli\Command\ListConnectionsCommand;
use Danilocgsilva\EntityCloneCli\DatabaseConnectionLister;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class ListConnectionsCommandTest extends TestCase
{
    private DatabaseConnectionLister $connectionLister;
    private ListConnectionsCommand $command;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->connectionLister = $this->createMock(DatabaseConnectionLister::class);
        $this->command = new ListConnectionsCommand($this->connectionLister);
        $this->tester = new CommandTester($this->command);
    }

    public function testCommandNameAndDescription(): void
    {
        $this->assertSame('app:list-connections', $this->command->getName());
        $this->assertSame(
            'List all registered database connections.',
            $this->command->getDescription()
        );
    }

    public function testExecuteListsConnectionsSuccessfully(): void
    {
        $this->connectionLister->expects($this->once())
            ->method('listConnections');

        $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $this->tester->getStatusCode());
        $this->assertStringContainsString(
            'Database Connections List',
            $this->tester->getDisplay()
        );
    }

    public function testExecuteReturnsFailureWhenListingThrowsException(): void
    {
        $this->connectionLister->expects($this->once())
            ->method('listConnections')
            ->willThrowException(new \RuntimeException('Could not retrieve connections'));

        $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $this->assertStringContainsString(
            'Error retrieving connections: Could not retrieve connections',
            $this->tester->getDisplay()
        );
    }
}
