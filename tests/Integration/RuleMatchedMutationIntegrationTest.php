<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Integration;

use Closure;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Exception\RuleConcurrencyConflictException;
use Maatify\Eligibility\Exception\RuleMutationSettlementException;
use Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory;
use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\Command\DeactivateRuleCommand;
use Maatify\Eligibility\Management\Command\ReactivateRuleCommand;
use Maatify\Eligibility\Management\Command\ReplaceDimensionRulesCommand;
use Maatify\Eligibility\Management\Command\UpdateRuleEffectCommand;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleCommandRepository;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleManagementQuery;
use Maatify\Eligibility\Management\ValueObject\DesiredRule;
use Maatify\Eligibility\Management\ValueObject\DesiredRuleCollection;
use Maatify\Eligibility\Tests\Support\IntegrationDatabase;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Effect and lifecycle commands through the shared matched mutation: the
 * create race, connection eligibility, typed conflicts and settlement.
 */
final class RuleMatchedMutationIntegrationTest extends TestCase
{
    private PDO $pdo;

    private PDO $observer;

    protected function setUp(): void
    {
        IntegrationDatabase::applySchema();
        $this->observer = IntegrationDatabase::connect();
        IntegrationDatabase::clearRules($this->observer);
        $this->pdo = IntegrationDatabase::connect();
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
        IntegrationDatabase::clearRules($this->observer);
    }

    /**
     * A concurrent create lands immediately before the first or the second
     * statement of the command that names the Rules table. Whatever the
     * position, success must mean that the stored Rule has the new value.
     *
     * @param Closure(PdoRuleCommandRepository, RuleIdentity): bool $command
     */
    #[Test]
    #[DataProvider('racedCommands')]
    public function aCommandNeverReportsSuccessForARuleItDidNotChange(Closure $command, string $column, string $expected, int $position, bool $hostTransaction): void
    {
        $identity = new RuleIdentity('product', '1', 'country', 'EG');
        $worker = $this->startWorker('create-before-statement', (string) $position);
        $pdo = IntegrationDatabase::connect((int) substr($this->readLine($worker), strlen('PORT:')));
        if ($hostTransaction) {
            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
        }

        $matched = $command(new PdoRuleCommandRepository($pdo), $identity);
        if ($hostTransaction) {
            $pdo->commit();
        }
        unset($pdo);
        $this->closeWorker($worker);

        $stored = (new PdoRuleManagementQuery($this->observer))->findByIdentity($identity);
        if ($position === 1) {
            self::assertTrue($matched, 'A Rule created before the command must be matched.');
        }
        self::assertSame($stored !== null, $matched, 'The outcome must agree with the stored Rule.');
        if ($stored !== null) {
            self::assertSame($expected, $this->stored($identity)[$column], 'The command reported success without changing the Rule.');
        }
    }

    /** @return iterable<string, array{Closure(PdoRuleCommandRepository, RuleIdentity): bool, string, string, int, bool}> */
    public static function racedCommands(): iterable
    {
        $commands = [
            'updateEffect' => [
                static fn(PdoRuleCommandRepository $repository, RuleIdentity $identity): bool => $repository->updateEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY)),
                'effect',
                'deny',
            ],
            'deactivate' => [
                static fn(PdoRuleCommandRepository $repository, RuleIdentity $identity): bool => $repository->deactivate(new DeactivateRuleCommand($identity)),
                'lifecycle',
                'inactive',
            ],
        ];
        foreach ($commands as $name => [$command, $column, $expected]) {
            foreach ([1, 2] as $position) {
                yield "$name, autocommit, before statement $position" => [$command, $column, $expected, $position, false];
                yield "$name, Host transaction, before statement $position" => [$command, $column, $expected, $position, true];
            }
        }
    }

    #[Test]
    #[DataProvider('ineligibleConnections')]
    public function anIneligibleConnectionIsRefusedBeforeAnyWrite(string $case): void
    {
        $identity = $this->createRule('1');
        $pdo = match ($case) {
            'custom statement class' => $this->withStatementClass(),
            'serializable' => $this->withSession('SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE'),
            'foreign keys off' => $this->withSession('SET SESSION foreign_key_checks = 0'),
            default => $this->withSession('SET SESSION autocommit = 0'),
        };
        $management = (new PdoEligibilityRuntimeFactory($pdo))->createManagementService();
        $commands = [
            static fn() => $management->updateRuleEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY)),
            static fn() => $management->deactivateRule(new DeactivateRuleCommand($identity)),
            static fn() => $management->reactivateRule(new ReactivateRuleCommand($identity)),
        ];

        foreach ($commands as $command) {
            try {
                $command();
                self::fail('An ineligible connection must be refused.');
            } catch (InvalidTransactionConfigurationException) {
                self::assertSame(['effect' => 'allow', 'lifecycle' => 'active'], $this->stored($identity));
            }
        }
        if ($case === 'autocommit off') {
            $pdo->exec('ROLLBACK');
        }

        // Replacement does not use the matched mutation and keeps its wider connection support.
        $management->replaceDimensionRules(new ReplaceDimensionRulesCommand(
            new Subject('product', '1'),
            'country',
            new DesiredRuleCollection(new DesiredRule('EG', RuleEffectEnum::DENY)),
        ));
        if ($case === 'autocommit off') {
            $pdo->exec('COMMIT');
        }
        self::assertSame(['effect' => 'deny', 'lifecycle' => 'active'], $this->stored($identity));
    }

    /** @return iterable<string, array{string}> */
    public static function ineligibleConnections(): iterable
    {
        foreach (['custom statement class', 'serializable', 'foreign keys off', 'autocommit off'] as $case) {
            yield $case => [$case];
        }
    }

    #[Test]
    public function aNonStrictSessionStaysSupported(): void
    {
        $identity = $this->createRule('1');
        $repository = new PdoRuleCommandRepository($this->withSession("SET SESSION sql_mode = ''"));

        self::assertTrue($repository->updateEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY)));
        self::assertTrue($repository->updateEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY)));
        self::assertSame('deny', $this->stored($identity)['effect']);
    }

    #[Test]
    #[DataProvider('columnCases')]
    public function theColumnCaseOfTheConnectionDoesNotAffectACommand(int $case): void
    {
        $identity = $this->createRule('1');
        $this->pdo->setAttribute(PDO::ATTR_CASE, $case);
        $management = (new PdoEligibilityRuntimeFactory($this->pdo))->createManagementService();

        $management->updateRuleEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY));
        $management->deactivateRule(new DeactivateRuleCommand($identity));
        self::assertSame(['effect' => 'deny', 'lifecycle' => 'inactive'], $this->stored($identity));
        $management->reactivateRule(new ReactivateRuleCommand($identity));
        self::assertSame(['effect' => 'deny', 'lifecycle' => 'active'], $this->stored($identity));
    }

    /** @return iterable<string, array{int}> */
    public static function columnCases(): iterable
    {
        yield 'upper' => [PDO::CASE_UPPER];
        yield 'lower' => [PDO::CASE_LOWER];
    }

    #[Test]
    public function aHostTransactionOwnsTheOutcomeOfACommand(): void
    {
        $identity = $this->createRule('1');
        $repository = new PdoRuleCommandRepository($this->pdo);
        $this->pdo->beginTransaction();

        self::assertTrue($repository->deactivate(new DeactivateRuleCommand($identity)));
        self::assertFalse($repository->deactivate(new DeactivateRuleCommand(new RuleIdentity('product', '1', 'country', 'FR'))));
        self::assertTrue($this->pdo->inTransaction());

        $this->pdo->commit();
        self::assertSame('inactive', $this->stored($identity)['lifecycle']);
    }

    #[Test]
    #[DataProvider('errorModes')]
    public function aLockTimeoutIsATypedConflictAndTheConnectionStaysUsable(int $mode): void
    {
        $identity = $this->createRule('1');
        $repository = new PdoRuleCommandRepository($this->pdo);
        $this->pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $worker = $this->startWorker('hold-rule');
        self::assertSame('LOCKED', $this->readLine($worker));
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);

        try {
            $repository->updateEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY));
            self::fail('Expected a typed concurrency conflict.');
        } catch (RuleConcurrencyConflictException $conflict) {
            self::assertNotNull($conflict->getPrevious());
            self::assertFalse($conflict->connectionDiscardRequired());
            self::assertFalse($conflict->transactionRolledBack());
        }

        fwrite($worker['input'], "GO\n");
        $this->closeWorker($worker);
        self::assertTrue($repository->updateEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY)));
        self::assertSame('deny', $this->stored($identity)['effect']);
    }

    /** @return iterable<string, array{int}> */
    public static function errorModes(): iterable
    {
        yield 'exception' => [PDO::ERRMODE_EXCEPTION];
        yield 'silent' => [PDO::ERRMODE_SILENT];
    }

    #[Test]
    public function aDeadlockIsATypedConflictThatRequiresANewConnection(): void
    {
        $first = $this->createRule('1');
        $second = $this->createRule('2');
        $repository = new PdoRuleCommandRepository($this->pdo);
        $this->pdo->beginTransaction();
        self::assertTrue($repository->updateEffect(new UpdateRuleEffectCommand($second, RuleEffectEnum::DENY)));
        $worker = $this->startWorker('cross-rule-deadlock');
        self::assertSame('LOCKED', $this->readLine($worker));

        try {
            $repository->updateEffect(new UpdateRuleEffectCommand($first, RuleEffectEnum::DENY));
            self::fail('Expected the deadlock to end this transaction.');
        } catch (RuleConcurrencyConflictException $conflict) {
            $previous = $conflict->getPrevious();
            self::assertInstanceOf(PDOException::class, $previous);
            self::assertSame(1213, $previous->errorInfo[1] ?? null);
            self::assertTrue($conflict->connectionDiscardRequired());
            self::assertTrue($conflict->transactionRolledBack());
        }
        $this->closeWorker($worker);

        try {
            $repository->updateEffect(new UpdateRuleEffectCommand($first, RuleEffectEnum::DENY));
            self::fail('A retired connection must be refused.');
        } catch (InvalidTransactionConfigurationException) {
            self::assertSame('allow', $this->stored($first)['effect']);
        }

        $fresh = new PdoRuleCommandRepository(IntegrationDatabase::connect());
        self::assertTrue($fresh->updateEffect(new UpdateRuleEffectCommand($first, RuleEffectEnum::DENY)));
    }

    #[Test]
    public function aLostConnectionIsReportedAsUnconfirmedAndKeepsItsCause(): void
    {
        $identity = $this->createRule('1');
        $statement = $this->pdo->query('SELECT CONNECTION_ID()');
        self::assertInstanceOf(PDOStatement::class, $statement);
        $connection = $statement->fetchColumn();
        self::assertIsInt($connection);
        $statement->closeCursor();
        $worker = $this->startWorker('kill-waiting', (string) $connection);
        self::assertSame('LOCKED', $this->readLine($worker));

        try {
            (new PdoRuleCommandRepository($this->pdo))->updateEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY));
            self::fail('Expected an unconfirmed mutation.');
        } catch (RuleMutationSettlementException $failure) {
            self::assertInstanceOf(PDOException::class, $failure->getPrevious());
        }
        $this->closeWorker($worker);
        self::assertSame('allow', $this->stored($identity)['effect']);
    }

    #[Test]
    public function aConnectionLostBeforeTheCommandIsReportedTheSameWay(): void
    {
        $identity = $this->createRule('1');
        $statement = $this->pdo->query('SELECT CONNECTION_ID()');
        self::assertInstanceOf(PDOStatement::class, $statement);
        $connection = $statement->fetchColumn();
        self::assertIsInt($connection);
        $statement->closeCursor();
        $this->observer->exec('KILL ' . $connection);

        try {
            (new PdoRuleCommandRepository($this->pdo))->deactivate(new DeactivateRuleCommand($identity));
            self::fail('Expected the lost connection to be reported.');
        } catch (RuleMutationSettlementException $failure) {
            self::assertInstanceOf(PDOException::class, $failure->getPrevious());
        }
        self::assertSame('active', $this->stored($identity)['lifecycle']);
    }

    #[Test]
    public function replacementWritesEffectAndLifecycleTogetherAndKeepsTheEffectOfAnOmittedRule(): void
    {
        $reused = $this->createRule('1');
        $omitted = (new PdoRuleCommandRepository($this->observer))
            ->create(new CreateRuleCommand(new Subject('product', '1'), 'country', 'SA', RuleEffectEnum::DENY))->naturalIdentity();
        $management = (new PdoEligibilityRuntimeFactory($this->pdo))->createManagementService();
        $management->deactivateRule(new DeactivateRuleCommand($reused));

        $management->replaceDimensionRules(new ReplaceDimensionRulesCommand(
            new Subject('product', '1'),
            'country',
            new DesiredRuleCollection(new DesiredRule('EG', RuleEffectEnum::DENY)),
        ));

        self::assertSame(['effect' => 'deny', 'lifecycle' => 'active'], $this->stored($reused));
        self::assertSame(['effect' => 'deny', 'lifecycle' => 'inactive'], $this->stored($omitted));
    }

    private function createRule(string $subjectId): RuleIdentity
    {
        return (new PdoRuleCommandRepository($this->observer))
            ->create(new CreateRuleCommand(new Subject('product', $subjectId), 'country', 'EG', RuleEffectEnum::ALLOW))
            ->naturalIdentity();
    }

    /** @return array{effect: string, lifecycle: string} */
    private function stored(RuleIdentity $identity): array
    {
        $rule = (new PdoRuleManagementQuery($this->observer))->findByIdentity($identity);
        self::assertNotNull($rule);

        return ['effect' => $rule->effect->value, 'lifecycle' => $rule->lifecycle->value];
    }

    private function withSession(string $statement): PDO
    {
        $this->pdo->exec($statement);

        return $this->pdo;
    }

    private function withStatementClass(): PDO
    {
        $statement = new class extends PDOStatement {};
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [$statement::class]);

        return $this->pdo;
    }

    /** @return array{process: resource, input: resource, output: resource} */
    private function startWorker(string ...$arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../Support/ConcurrencyWorker.php', ...array_values($arguments)],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 10);

        return ['process' => $process, 'input' => $pipes[0], 'output' => $pipes[1]];
    }

    /** @param array{process: resource, input: resource, output: resource} $worker */
    private function readLine(array $worker): string
    {
        $line = fgets($worker['output']);
        self::assertIsString($line, 'The concurrency worker did not report in time.');

        return trim($line);
    }

    /** @param array{process: resource, input: resource, output: resource} $worker */
    private function closeWorker(array $worker): void
    {
        fclose($worker['input']);
        $output = stream_get_contents($worker['output']);
        fclose($worker['output']);
        self::assertSame(0, proc_close($worker['process']), $output === false ? '' : $output);
    }
}
