<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli\Command;

use Danilocgsilva\EntityClone\Data\Field;
use Danilocgsilva\EntityClone\DatabaseWorks;
use Danilocgsilva\EntityCloneCli\Helpers;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'anatomy:compare-fields',
    description: 'Compare fields in the same table across two database connections.'
)]
class CompareFieldsCommand extends BaseCommand
{
    protected function configure(): void
    {
        $this
            ->addOption('connection-id-1', 'c1', InputOption::VALUE_REQUIRED, 'First database connection ID')
            ->addOption('connection-id-2', 'c2', InputOption::VALUE_REQUIRED, 'Second database connection ID')
            ->addOption('database-name', 'd', InputOption::VALUE_REQUIRED, 'Common database name')
            ->addOption('table-name', 't', InputOption::VALUE_REQUIRED, 'Common table name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Database Table Fields Comparison');

        try {
            $connections = $this->resolveTwoConnections($input, $io);
            if (!$connections) {
                return Command::FAILURE;
            }

            [$access1, $access2] = $connections;
            $databases1 = (new DatabaseWorks($access1))->listDatabasesNames();
            $databases2 = (new DatabaseWorks($access2))->listDatabasesNames();
            $commonDatabases = array_values(array_intersect($databases1, $databases2));
            sort($commonDatabases);

            $databaseName = $this->selectCommonValue(
                $input->getOption('database-name'),
                $commonDatabases,
                $io,
                'database',
                'Pick a database number to compare fields'
            );
            if ($databaseName === null) {
                return Command::FAILURE;
            }

            $domain1 = Helpers::createDomainFromDatabaseConnectionEntity($access1);
            $domain2 = Helpers::createDomainFromDatabaseConnectionEntity($access2);
            $tables1 = $domain1->listTables($databaseName);
            $tables2 = $domain2->listTables($databaseName);
            $commonTables = array_values(array_intersect($tables1, $tables2));
            sort($commonTables);

            $tableName = $this->selectCommonValue(
                $input->getOption('table-name'),
                $commonTables,
                $io,
                'table',
                'Pick a table number to compare fields'
            );
            if ($tableName === null) {
                return Command::FAILURE;
            }

            $qualifiedTable = sprintf(
                '`%s`.`%s`',
                str_replace('`', '``', $databaseName),
                str_replace('`', '``', $tableName)
            );
            $fields1 = $this->indexFields($domain1->getFieldsFromTable($qualifiedTable));
            $fields2 = $this->indexFields($domain2->getFieldsFromTable($qualifiedTable));

            $this->displayComparison(
                $io,
                $fields1,
                $fields2,
                $databaseName,
                $tableName,
                $access1->getName(),
                $access2->getName()
            );
        } catch (\Exception $e) {
            $io->error('Error comparing table fields: ' . $e->getMessage());
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function selectCommonValue(
        mixed $providedValue,
        array $availableValues,
        SymfonyStyle $io,
        string $kind,
        string $question
    ): ?string {
        if ($providedValue !== null && $providedValue !== '') {
            if (!in_array($providedValue, $availableValues, true)) {
                $io->error("The selected {$kind} '{$providedValue}' is not common to both connections.");
                return null;
            }

            return $providedValue;
        }

        if ($availableValues === []) {
            $io->error("No common {$kind}s found between the two connections.");
            return null;
        }

        $io->section('Common ' . $kind . 's:');
        foreach ($availableValues as $index => $value) {
            $io->writeln(sprintf('%d. %s', $index + 1, $value));
        }

        $selection = (int) $io->ask($question);
        if ($selection < 1 || $selection > count($availableValues)) {
            $io->error('Invalid selection.');
            return null;
        }

        return $availableValues[$selection - 1];
    }

    /**
     * @param Field[] $fields
     * @return array<string, Field>
     */
    private function indexFields(array $fields): array
    {
        $indexed = [];
        foreach ($fields as $field) {
            $indexed[$field->name] = $field;
        }

        return $indexed;
    }

    /**
     * @param array<string, Field> $fields1
     * @param array<string, Field> $fields2
     */
    private function displayComparison(
        SymfonyStyle $io,
        array $fields1,
        array $fields2,
        string $databaseName,
        string $tableName,
        string $connectionName1,
        string $connectionName2
    ): void {
        $fieldNames = array_unique(array_merge(array_keys($fields1), array_keys($fields2)));
        sort($fieldNames);

        $rows = [];
        foreach ($fieldNames as $fieldName) {
            $field1 = $fields1[$fieldName] ?? null;
            $field2 = $fields2[$fieldName] ?? null;
            $rows[] = [
                $fieldName,
                $field1?->type ?? '-',
                $field1 ? ($field1->null ? 'YES' : 'NO') : '-',
                $field1 ? ($field1->default ?? 'NULL') : '-',
                $field1?->key ?? '-',
                $field1?->extra ?? '-',
                $field1?->comment ?? '-',
                $field1?->collation ?? '-',
                $field2?->type ?? '-',
                $field2 ? ($field2->null ? 'YES' : 'NO') : '-',
                $field2 ? ($field2->default ?? 'NULL') : '-',
                $field2?->key ?? '-',
                $field2?->extra ?? '-',
                $field2?->comment ?? '-',
                $field2?->collation ?? '-',
                $this->fieldStatus($field1, $field2),
            ];
        }

        $io->section("Field comparison for '{$databaseName}.{$tableName}'");
        $io->text("(1) Connection: {$connectionName1}");
        $io->text("(2) Connection: {$connectionName2}");
        $io->table(
            [
                'Field',
                'Type (1)', 'Null (1)', 'Default (1)', 'Key (1)', 'Extra (1)', 'Comment (1)', 'Collation (1)',
                'Type (2)', 'Null (2)', 'Default (2)', 'Key (2)', 'Extra (2)', 'Comment (2)', 'Collation (2)',
                'Status',
            ],
            $rows
        );

        $this->displaySummary($io, $fields1, $fields2, $connectionName1, $connectionName2);
    }

    private function fieldStatus(?Field $field1, ?Field $field2): string
    {
        if ($field1 === null) {
            return 'Only in connection 2';
        }
        if ($field2 === null) {
            return 'Only in connection 1';
        }

        return $this->fieldDifferences($field1, $field2) === [] ? 'Identical' : 'Different';
    }

    /**
     * @param array<string, Field> $fields1
     * @param array<string, Field> $fields2
     */
    private function displaySummary(
        SymfonyStyle $io,
        array $fields1,
        array $fields2,
        string $connectionName1,
        string $connectionName2
    ): void {
        $onlyInFirst = array_values(array_diff(array_keys($fields1), array_keys($fields2)));
        $onlyInSecond = array_values(array_diff(array_keys($fields2), array_keys($fields1)));
        $sharedFields = array_intersect_key($fields1, $fields2);
        $identicalCount = 0;
        $differences = [];

        foreach ($sharedFields as $fieldName => $field1) {
            $fieldDifferences = $this->fieldDifferences(
                $field1,
                $fields2[$fieldName],
                $connectionName1,
                $connectionName2
            );
            if ($fieldDifferences === []) {
                $identicalCount++;
                continue;
            }

            $differences[] = sprintf('%s: %s', $fieldName, implode('; ', $fieldDifferences));
        }

        foreach ($onlyInFirst as $fieldName) {
            $differences[] = "{$fieldName}: exists only in connection 1 [{$connectionName1}]";
        }
        foreach ($onlyInSecond as $fieldName) {
            $differences[] = "{$fieldName}: exists only in connection 2 [{$connectionName2}]";
        }

        $io->section('Summary');
        $io->writeln(sprintf('Fields in connection 1 [%s]: %d', $connectionName1, count($fields1)));
        $io->writeln(sprintf('Fields in connection 2 [%s]: %d', $connectionName2, count($fields2)));
        $io->writeln(sprintf('Identical fields: %d', $identicalCount));

        $io->text(sprintf(
            'Fields existing in connection 1 [%s] but not in connection 2 [%s]:',
            $connectionName1,
            $connectionName2
        ));
        if ($onlyInFirst === []) {
            $io->text('None');
        } else {
            $io->listing($onlyInFirst);
        }

        $io->text(sprintf(
            'Fields existing in connection 2 [%s] but not in connection 1 [%s]:',
            $connectionName2,
            $connectionName1
        ));
        if ($onlyInSecond === []) {
            $io->text('None');
        } else {
            $io->listing($onlyInSecond);
        }

        $io->text('Differences for non-identical fields:');
        if ($differences === []) {
            $io->text('None');
        } else {
            $io->listing($differences);
        }
    }

    /**
     * @return string[]
     */
    private function fieldDifferences(
        Field $field1,
        Field $field2,
        string $connectionName1 = 'connection 1',
        string $connectionName2 = 'connection 2'
    ): array {
        $metadata1 = [
            'Type' => $field1->type,
            'Null' => $field1->null ? 'YES' : 'NO',
            'Key' => $field1->key,
            'Default' => $field1->default,
            'Extra' => $field1->extra,
            'Comment' => $field1->comment,
            'Collation' => $field1->collation,
        ];
        $metadata2 = [
            'Type' => $field2->type,
            'Null' => $field2->null ? 'YES' : 'NO',
            'Key' => $field2->key,
            'Default' => $field2->default,
            'Extra' => $field2->extra,
            'Comment' => $field2->comment,
            'Collation' => $field2->collation,
        ];

        $differences = [];
        foreach ($metadata1 as $attribute => $value1) {
            $value2 = $metadata2[$attribute];
            if ($value1 !== $value2) {
                $differences[] = sprintf(
                    '%s (connection 1 [%s]: %s, connection 2 [%s]: %s)',
                    $attribute,
                    $connectionName1,
                    $this->formatMetadataValue($value1),
                    $connectionName2,
                    $this->formatMetadataValue($value2)
                );
            }
        }

        return $differences;
    }

    private function formatMetadataValue(string|bool|null $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $value ? 'YES' : 'NO';
        }
        if ($value === '') {
            return '(empty)';
        }

        return "'" . str_replace("'", "\\'", $value) . "'";
    }
}
