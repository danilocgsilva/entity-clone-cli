<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Danilocgsilva\EntityCloneCli\Command\GetCreateTableStatementCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class GetCreateTableStatementCommandTest extends TestCase
{
    private GetCreateTableStatementCommand $command;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->command = new GetCreateTableStatementCommand();
        $this->tester = new CommandTester($this->command);
    }

    public function testCommandNameAndDescription(): void
    {
        $this->assertSame(
            'app:get-create-table-statement',
            $this->command->getName()
        );
        $this->assertSame(
            'Get the CREATE TABLE statement for a given table.',
            $this->command->getDescription()
        );
    }

    public function testConfigureAddsOptions(): void
    {
        $definition = $this->command->getDefinition();

        $this->assertTrue($definition->hasOption('connection-id'));
        $this->assertTrue($definition->hasOption('database-name'));
        $this->assertTrue($definition->hasOption('table-name'));
    }

    public function testConfigureAddsOptionShortcuts(): void
    {
        $definition = $this->command->getDefinition();

        $this->assertSame('c', $definition->getOption('connection-id')->getShortcut());
        $this->assertSame('d', $definition->getOption('database-name')->getShortcut());
        $this->assertSame('t', $definition->getOption('table-name')->getShortcut());
    }

    public function testExecuteReturnsFailureWhenDatabaseIsNotConfigured(): void
    {
        $this->withDatabaseEnvCleared(function (): void {
            $this->tester->execute([
                '--connection-id' => '1',
                '--database-name' => 'test_db',
                '--table-name' => 'test_table',
            ]);
        });

        $this->assertSame(Command::FAILURE, $this->tester->getStatusCode());
        $this->assertStringContainsString('Create Table Statement', $this->tester->getDisplay());
        $this->assertStringContainsString(
            'Error retrieving create table statement',
            $this->tester->getDisplay()
        );
    }

    /**
     * Runs $callback with database environment variables cleared and restores
     * their previous values afterwards.
     */
    private function withDatabaseEnvCleared(callable $callback): void
    {
        $keys = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_NAME_TEST', 'DB_USER', 'DB_PASSWORD', 'APP_ENV'];
        $backup = [];
        foreach ($keys as $key) {
            $backup[$key] = getenv($key);
            putenv($key);
        }

        try {
            $callback();
        } finally {
            foreach ($backup as $key => $value) {
                putenv($value === false ? $key : "$key=$value");
            }
        }
    }
}
