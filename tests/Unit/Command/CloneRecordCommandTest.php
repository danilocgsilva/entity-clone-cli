<?php

declare(strict_types=1);

namespace Danilocgsilva\EntityCloneCli\Tests\Unit\Command;

use Danilocgsilva\EntityCloneCli\Command\CloneRecordCommand;
use Danilocgsilva\EntityCloneCli\Command\DataCollectors\CloneRecordDataCollector;
use Danilocgsilva\EntityCloneCli\DatabaseConnectionLister;
use Danilocgsilva\EntityClone\Exceptions\ForeignKeyConstraintViolationException;
use Danilocgsilva\EntityClone\Entities\DatabaseAccess;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use PDO;

class CloneRecordCommandTest extends TestCase
{
    private DatabaseConnectionLister $connectionLister;
    private CloneRecordCommand $command;
    private CommandTester $tester;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->connectionLister = $this->createMock(DatabaseConnectionLister::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->command = new CloneRecordCommand($this->connectionLister, $this->entityManager);
        $this->tester = new CommandTester($this->command);
    }

    public function testConfigureAddsAllOptions(): void
    {
        $definition = $this->command->getDefinition();
        $this->assertTrue($definition->hasOption('source-connection-id'));
        $this->assertTrue($definition->hasOption('target-connection-id'));
        $this->assertTrue($definition->hasOption('source-database-name'));
        $this->assertFalse($definition->hasOption('target-database-name'));
        $this->assertTrue($definition->hasOption('table-name'));
        $this->assertTrue($definition->hasOption('record-id'));
        $this->assertTrue($definition->hasOption('clone-id'));
        $this->assertTrue($definition->hasOption('disable-foreign-keys'));
        $this->assertTrue($definition->hasOption('field-values'));
    }

    public function testCollectorDoesNotListConnectionsWhenBothIdsAreProvided(): void
    {
        $sourceConnection = new DatabaseAccess();
        $sourceConnection->setId(1);
        $targetConnection = new DatabaseAccess();
        $targetConnection->setId(2);

        $repository = $this->createMock(EntityRepository::class);
        $repository->expects(self::once())
            ->method('findAll')
            ->willReturn([$sourceConnection, $targetConnection]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')
            ->with(DatabaseAccess::class)
            ->willReturn($repository);

        $command = new CloneRecordCommand($this->connectionLister, $entityManager);
        $input = new ArrayInput([
            '--source-connection-id' => '1',
            '--target-connection-id' => '2',
            '--source-database-name' => 'app',
            '--table-name' => 'users',
            '--record-id' => '42',
        ], $command->getDefinition());
        $output = new BufferedOutput();
        $collector = new CloneRecordDataCollector(
            $input,
            new SymfonyStyle($input, $output),
            $entityManager
        );

        $data = $collector->collect();

        self::assertSame(1, $data['sourceConnectionId']);
        self::assertSame(2, $data['targetConnectionId']);
        self::assertSame('', $output->fetch());
    }

    public function testExecuteReturnsFailureWhenCollectorReturnsNoData(): void
    {
        $this->tester->execute([]);
        $this->assertSame(1, $this->tester->getStatusCode());
    }

    public function testExecuteDisplaysForeignKeyValuesForConstraintViolation(): void
    {
        $pdo = $this->createStub(PDO::class);
        $command = new class($this->connectionLister, $this->entityManager, $pdo) extends CloneRecordCommand {
            public function __construct(
                DatabaseConnectionLister $connectionLister,
                EntityManagerInterface $entityManager,
                private PDO $pdo
            ) {
                parent::__construct($connectionLister, $entityManager);
            }

            protected function makeDataCollector(
                InputInterface $input,
                SymfonyStyle $io,
                EntityManagerInterface $em
            ): CloneRecordDataCollector {
                return new class($input, $io, $em) extends CloneRecordDataCollector {
                    public function collect(): ?array
                    {
                        return [
                            'sourceDatabaseName' => 'app',
                            'tableName' => 'child',
                            'recordId' => 42,
                            'sourceConnectionId' => 1,
                            'targetConnectionId' => 2,
                        ];
                    }
                };
            }

            protected function getPdoFromDatabaseAccessId(int $id, EntityManagerInterface $em): PDO
            {
                return $this->pdo;
            }

            protected function listDatabases(PDO $pdo, bool $excludeSystem): array
            {
                return ['app'];
            }

            protected function listTables(PDO $pdo, string $database): array
            {
                return ['child'];
            }

            protected function getEntry(PDO $pdo, string $database, string $table, int $id): array
            {
                return ['id' => $id, 'owner_id' => 17, 'tenant_id' => 5];
            }

            protected function getTableForeignKeys(PDO $pdo, string $database, string $table): array
            {
                return [[
                    'column_name' => 'owner_id',
                    'referenced_database_name' => 'identity',
                    'referenced_table_name' => 'users',
                ], [
                    'column_name' => 'tenant_id',
                    'referenced_database_name' => 'app',
                    'referenced_table_name' => 'tenants',
                ]];
            }

            protected function cloneRecordSecure(
                PDO $source,
                PDO $target,
                string $table,
                string|int $id,
                bool $cloneId = false,
                array $fieldValues = [],
                bool $disableForeignKeys = false
            ): string {
                throw new ForeignKeyConstraintViolationException(
                    new \PDOException('SQLSTATE[23000]: Integrity constraint violation: 1452')
                );
            }
        };
        $tester = new CommandTester($command);
        $tester->execute([
            '--clone-id' => true,
            '--disable-foreign-keys' => true,
            '--field-values' => 'owner_id:17',
        ]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Integrity constraint violation', $tester->getDisplay());
        $this->assertStringContainsString('owner_id', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/owner_id\s+17\s+identity\.users/', $tester->getDisplay());
        $this->assertMatchesRegularExpression('/tenant_id\s+5\s+tenants/', $tester->getDisplay());
        $this->assertStringContainsString(
            "--record-id='42' --clone-id --disable-foreign-keys --field-values='owner_id:17' --no-interaction",
            $tester->getDisplay()
        );
    }

    public function testExecutePrintsReplayCommandAfterAnException(): void
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $pdo = $this->createStub(PDO::class);
        $command = new class($this->connectionLister, $entityManager, $pdo) extends CloneRecordCommand {
            public function __construct(
                DatabaseConnectionLister $connectionLister,
                EntityManagerInterface $entityManager,
                private PDO $pdo
            ) {
                parent::__construct($connectionLister, $entityManager);
            }

            protected function makeDataCollector(
                InputInterface $input,
                SymfonyStyle $io,
                EntityManagerInterface $em
            ): CloneRecordDataCollector {
                return new class($input, $io, $em) extends CloneRecordDataCollector {
                    public function collect(): ?array
                    {
                        return [
                            'sourceDatabaseName' => 'source db',
                            'tableName' => 'users table',
                            'recordId' => 42,
                            'sourceConnectionId' => 1,
                            'targetConnectionId' => 2,
                        ];
                    }
                };
            }

            protected function getPdoFromDatabaseAccessId(int $id, EntityManagerInterface $em): PDO
            {
                return $this->pdo;
            }

            protected function listDatabases(PDO $pdo, bool $excludeSystem): array
            {
                throw new \RuntimeException('Database lookup failed.');
            }
        };
        $tester = new CommandTester($command);

        $tester->execute([
            '--source-connection-id' => '1',
            '--target-connection-id' => '2',
            '--source-database-name' => 'source db',
            '--table-name' => 'users table',
            '--record-id' => '42',
            '--clone-id' => true,
            '--disable-foreign-keys' => true,
            '--field-values' => 'owner_id:17',
        ]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Database lookup failed.', $tester->getDisplay());
        $this->assertStringContainsString(
            "php bin/console app:clone-record --source-connection-id='1' --target-connection-id='2' "
            . "--source-database-name='source db' --table-name='users table' --record-id='42' "
            . "--clone-id --disable-foreign-keys --field-values='owner_id:17' --no-interaction",
            $tester->getDisplay()
        );
        self::assertGreaterThan(
            strpos($tester->getDisplay(), 'Database lookup failed.'),
            strpos($tester->getDisplay(), 'To repeat this command')
        );
    }

    public function testExecutePrintsPartialReplayCommandWhenCollectionFails(): void
    {
        $command = new class($this->connectionLister, $this->entityManager) extends CloneRecordCommand {
            protected function makeDataCollector(
                InputInterface $input,
                SymfonyStyle $io,
                EntityManagerInterface $em
            ): CloneRecordDataCollector {
                return new class($input, $io, $em) extends CloneRecordDataCollector {
                    public function collect(): ?array
                    {
                        return null;
                    }

                    public function getCollectedData(): array
                    {
                        return [
                            'sourceConnectionId' => 17,
                            'targetConnectionId' => 22,
                            'sourceDatabaseName' => 'app',
                        ];
                    }
                };
            }
        };
        $tester = new CommandTester($command);

        $tester->execute([]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString(
            "php bin/console app:clone-record --source-connection-id='17' "
            . "--target-connection-id='22' --source-database-name='app' --no-interaction",
            $tester->getDisplay()
        );
        self::assertStringNotContainsString('--table-name=', $tester->getDisplay());
    }

    #[DataProvider('cloneSelections')]
    public function testExecuteHappyPath(
        string $databaseSelection,
        string $tableSelection,
        ?string $cloneIdAnswer,
        bool $expectedCloneId,
        bool $cloneIdOption,
        ?string $fieldValuesOption,
        ?string $fieldValuesAnswer,
        array $expectedFieldValues,
        bool $disableForeignKeysOption,
        ?string $disableForeignKeysAnswer,
        bool $expectedDisableForeignKeys
    ): void
    {
        $sourcePdo = $this->createMock(PDO::class);
        $targetPdo = $this->createMock(PDO::class);

        $dbAccess1 = new DatabaseAccess();
        $dbAccess1->setId(1);
        $dbAccess1->setName('Source');
        $dbAccess1->setHost('localhost');
        $dbAccess1->setUser('source_user');
        $dbAccess1->setDatabaseName('db_src');
        $dbAccess1->setPort(3306);

        $dbAccess2 = new DatabaseAccess();
        $dbAccess2->setId(2);
        $dbAccess2->setName('Target');
        $dbAccess2->setHost('localhost');
        $dbAccess2->setUser('target_user');
        $dbAccess2->setDatabaseName('db_tgt');
        $dbAccess2->setPort(3306);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findAll')->willReturn([$dbAccess1, $dbAccess2]);
        $this->entityManager->method('getRepository')->willReturn($repository);

        $connectionLister = $this->connectionLister;
        $connectionLister->method('listConnections');

        $em = $this->entityManager;

        $command = new class($connectionLister, $em, $sourcePdo, $targetPdo) extends CloneRecordCommand {
            public function __construct(
                DatabaseConnectionLister $connectionLister,
                EntityManagerInterface $em,
                private PDO $sourcePdo,
                private PDO $targetPdo,
            ) {
                parent::__construct($connectionLister, $em);
            }

            protected function getPdoFromDatabaseAccessId(int $id, EntityManagerInterface $em): PDO
            {
                return $id === 1 ? $this->sourcePdo : $this->targetPdo;
            }

            protected function listDatabases(PDO $pdo, bool $excludeSystem): array
            {
                return ['db_src'];
            }

            protected function listTables(PDO $pdo, string $database): array
            {
                $this->listedDatabases[$pdo === $this->sourcePdo ? 'source' : 'target'] = $database;
                return ['users'];
            }

            protected function cloneRecordSecure(
                PDO $source,
                PDO $target,
                string $table,
                string|int $id,
                bool $cloneId = false,
                array $fieldValues = [],
                bool $disableForeignKeys = false
            ): string {
                $this->clonedTableName = $table;
                $this->cloneIdRequested = $cloneId;
                $this->requestedFieldValues = $fieldValues;
                $this->disableForeignKeysRequested = $disableForeignKeys;
                return $this->cloneWarning;
            }

            public ?string $clonedTableName = null;
            public bool $cloneIdRequested = false;
            public bool $disableForeignKeysRequested = false;
            public array $requestedFieldValues = [];
            public string $cloneWarning = '';
            public array $listedDatabases = [];

            protected function makeDataCollector(InputInterface $input, SymfonyStyle $io, EntityManagerInterface $em): CloneRecordDataCollector
            {
                $sourcePdo = $this->sourcePdo;
                $targetPdo = $this->targetPdo;

                return new class($input, $io, $em, $sourcePdo, $targetPdo) extends CloneRecordDataCollector {
                    public function __construct(
                        InputInterface $input,
                        SymfonyStyle $io,
                        EntityManagerInterface $em,
                        private PDO $sourcePdo,
                        private PDO $targetPdo,
                    ) {
                        parent::__construct($input, $io, $em);
                    }

                    public function collect(): ?array
                    {
                        return parent::collect();
                    }

                    protected function createPdoFromDatabaseConnectionEntity(DatabaseAccess $dbAccess): PDO
                    {
                        return $dbAccess->getId() === 1 ? $this->sourcePdo : $this->targetPdo;
                    }

                    protected function listDatabases(PDO $pdo, bool $excludeSystem): array
                    {
                        return ['db_src'];
                    }

                    protected function listTables(PDO $pdo, string $databaseName): array
                    {
                        return ['users', 'accounts'];
                    }
                };
            }
        };

        $tester = new CommandTester($command);
        $inputs = ['1', '2', $databaseSelection, $tableSelection];
        if ($fieldValuesOption === null) {
            $inputs[] = $fieldValuesAnswer ?? '';
        }
        if ($cloneIdAnswer !== null) {
            $inputs[] = $cloneIdAnswer;
        }
        if (!$disableForeignKeysOption) {
            $inputs[] = $disableForeignKeysAnswer ?? 'no';
        }
        $tester->setInputs($inputs);
        $options = ['--record-id' => '42'];
        if ($cloneIdOption) {
            $options['--clone-id'] = true;
        }
        if ($fieldValuesOption !== null) {
            $options['--field-values'] = $fieldValuesOption;
        }
        if ($disableForeignKeysOption) {
            $options['--disable-foreign-keys'] = true;
        }
        $tester->execute($options);

        $output = $tester->getDisplay();

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertSame('users', $command->clonedTableName);
        $this->assertSame($expectedCloneId, $command->cloneIdRequested);
        $this->assertSame($expectedDisableForeignKeys, $command->disableForeignKeysRequested);
        $this->assertSame($expectedFieldValues, $command->requestedFieldValues);
        $this->assertSame(
            ['source' => 'db_src', 'target' => 'db_src'],
            $command->listedDatabases
        );
        $this->assertStringContainsString('Clone Database Record', $output);
        if ($fieldValuesOption === null) {
            $this->assertStringContainsString('Enter field values', $output);
        }
        $this->assertStringContainsString(
            "Available databases on the source connection 'Source' (ID 1)",
            $output
        );
        $this->assertStringContainsString('source_user', $output);
        $this->assertStringContainsString('db_src', $output);
        $this->assertStringContainsString(
            "Available tables in source database 'db_src' on connection 'Source'",
            $output
        );
        $this->assertStringContainsString('accounts', $output);
        $this->assertStringContainsString('users', $output);
        $this->assertStringContainsString('Record with ID 42 cloned successfully', $output);
        $replayCommand = "php bin/console app:clone-record --source-connection-id='1' "
            . "--target-connection-id='2' --source-database-name='db_src' "
            . "--table-name='users' --record-id='42'";
        if ($expectedCloneId) {
            $replayCommand .= ' --clone-id';
        }
        if ($expectedDisableForeignKeys) {
            $replayCommand .= ' --disable-foreign-keys';
        }
        $replayFieldValues = $fieldValuesOption ?? $fieldValuesAnswer;
        if ($replayFieldValues !== null && trim($replayFieldValues) !== '') {
            $replayCommand .= ' --field-values=' . escapeshellarg(trim($replayFieldValues));
        }
        $replayCommand .= ' --no-interaction';
        $this->assertStringContainsString($replayCommand, $output);

        $command->cloneWarning = 'Warning: Source fields missing from the target table were omitted: email';
        $tester->setInputs($inputs);
        $tester->execute($options);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('[WARNING]', $tester->getDisplay());
        $this->assertStringContainsString('Source fields missing from the target table', $tester->getDisplay());
        $this->assertStringContainsString('email', $tester->getDisplay());
    }

    public static function cloneSelections(): array
    {
        return [
            'numbers, do not clone id' => ['1', '2', 'no', false, false, null, '', [], false, 'no', false],
            'names, do not clone id' => ['db_src', 'users', 'no', false, false, null, '', [], false, 'no', false],
            'confirm clone id' => ['1', '2', 'yes', true, false, null, '', [], false, 'no', false],
            'clone id option' => ['1', '2', null, true, true, null, '', [], false, 'no', false],
            'confirm disabling foreign keys' => ['1', '2', 'no', false, false, null, '', [], false, 'yes', true],
            'disable foreign keys option' => ['1', '2', 'no', false, false, null, '', [], true, null, true],
            'prompt for custom values' => [
                '1',
                '2',
                'no',
                false,
                false,
                null,
                'ctrl_star21_acao_id : 12, ctrl_star21_tipo_alteracao_id: 5',
                [
                    'ctrl_star21_acao_id' => '12',
                    'ctrl_star21_tipo_alteracao_id' => '5',
                ],
                false,
                'no',
                false,
            ],
            'custom values allow spaces' => [
                '1',
                '2',
                'no',
                false,
                false,
                'ctrl_star21_acao_id : 12, ctrl_star21_tipo_alteracao_id: 5',
                null,
                [
                    'ctrl_star21_acao_id' => '12',
                    'ctrl_star21_tipo_alteracao_id' => '5',
                ],
                false,
                'no',
                false,
            ],
        ];
    }
}
