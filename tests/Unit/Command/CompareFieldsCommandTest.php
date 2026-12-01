<?php

declare(strict_types=1);

namespace Tests\Unit\Command;

use Danilocgsilva\EntityClone\Data\Field;
use Danilocgsilva\EntityCloneCli\Command\CompareFieldsCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

class CompareFieldsCommandTest extends TestCase
{
    public function testCommandNameAndDescription(): void
    {
        $command = new CompareFieldsCommand();

        $this->assertSame('anatomy:compare-fields', $command->getName());
        $this->assertSame(
            'Compare fields in the same table across two database connections.',
            $command->getDescription()
        );
    }

    public function testConfigureAddsConnectionDatabaseAndTableOptions(): void
    {
        $definition = (new CompareFieldsCommand())->getDefinition();

        $this->assertTrue($definition->hasOption('connection-id-1'));
        $this->assertTrue($definition->hasOption('connection-id-2'));
        $this->assertTrue($definition->hasOption('database-name'));
        $this->assertTrue($definition->hasOption('table-name'));
        $this->assertSame('c1', $definition->getOption('connection-id-1')->getShortcut());
        $this->assertSame('c2', $definition->getOption('connection-id-2')->getShortcut());
        $this->assertSame('d', $definition->getOption('database-name')->getShortcut());
        $this->assertSame('t', $definition->getOption('table-name')->getShortcut());
    }

    public function testSummaryCountsFieldsAndDescribesDifferences(): void
    {
        $command = new CompareFieldsCommand();
        $output = new BufferedOutput();
        $io = new SymfonyStyle(new ArrayInput([]), $output);
        $fields1 = [
            'id' => $this->field('id', 'int', 'NO', 'PRI', null, 'auto_increment', ''),
            'name' => $this->field('name', 'varchar(10)', 'YES', '', null, '', ''),
            'legacy' => $this->field('legacy', 'int', 'NO', '', null, '', ''),
        ];
        $fields2 = [
            'id' => $this->field('id', 'int', 'NO', 'PRI', null, 'auto_increment', ''),
            'name' => $this->field('name', 'varchar(20)', 'YES', '', null, '', ''),
            'created_at' => $this->field('created_at', 'timestamp', 'NO', '', null, '', ''),
        ];

        $displayComparison = new \ReflectionMethod($command, 'displayComparison');
        $displayComparison->invoke(
            $command,
            $io,
            $fields1,
            $fields2,
            'app',
            'users',
            'Source database',
            'Target database'
        );
        $display = $output->fetch();

        $this->assertStringContainsString('(1) Connection: Source database', $display);
        $this->assertStringContainsString('(2) Connection: Target database', $display);
        $this->assertStringContainsString('Fields in connection 1 [Source database]: 3', $display);
        $this->assertStringContainsString('Fields in connection 2 [Target database]: 3', $display);
        $this->assertStringContainsString('Identical fields: 1', $display);
        $this->assertStringContainsString(
            'Fields existing in connection 1 [Source database] but not in connection 2 [Target database]:',
            $display
        );
        $this->assertStringContainsString(
            'Fields existing in connection 2 [Target database] but not in connection 1 [Source database]:',
            $display
        );
        $this->assertStringContainsString('legacy', $display);
        $this->assertStringContainsString('created_at', $display);
        $this->assertStringContainsString(
            "Type (connection 1 [Source database]: 'varchar(10)', connection 2 [Target database]: 'varchar(20)')",
            $display
        );
    }

    private function field(
        string $name,
        string $type,
        string $nullable,
        string $key,
        ?string $default,
        string $extra,
        string $comment
    ): Field {
        return Field::fromRow([
            'Field' => $name,
            'Type' => $type,
            'Null' => $nullable,
            'Key' => $key,
            'Default' => $default,
            'Extra' => $extra,
            'Comment' => $comment,
            'Collation' => null,
            'Privileges' => '',
        ]);
    }
}
