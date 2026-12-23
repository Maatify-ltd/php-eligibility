<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Integration;

use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Exception\RuleConcurrencyConflictException;
use Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory;
use Maatify\Eligibility\Management\Command\CleanupSubjectCommand;
use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\Command\DeactivateRuleCommand;
use Maatify\Eligibility\Management\Command\ReplaceDimensionRulesCommand;
use Maatify\Eligibility\Management\Command\UpdateRuleEffectCommand;
use Maatify\Eligibility\Management\Criteria\RuleCriteria;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleCommandRepository;
use Maatify\Eligibility\Management\Service\EligibilityManagementServiceInterface;
use Maatify\Eligibility\Management\ValueObject\DesiredRule;
use Maatify\Eligibility\Management\ValueObject\DesiredRuleCollection;
use Maatify\Eligibility\Tests\Support\IntegrationDatabase;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Replacement must work on the current committed Rules, even when a Host
 * transaction already holds an older snapshot or another command is running.
 */
final class RuleReplacementIsolationIntegrationTest extends TestCase
{
    private PDO $pdo;

    private PDO $other;

    private EligibilityManagementServiceInterface $management;

    private EligibilityManagementServiceInterface $concurrent;

    private Subject $subject;

    protected function setUp(): void
    {
        IntegrationDatabase::applySchema();
        $this->pdo = IntegrationDatabase::connect();
        $this->other = IntegrationDatabase::connect();
        IntegrationDatabase::clearRules($this->other);
        $this->management = (new PdoEligibilityRuntimeFactory($this->pdo))->createManagementService();
        $this->concurrent = (new PdoEligibilityRuntimeFactory($this->other))->createManagementService();
        $this->subject = new Subject('product', '1');
        $this->concurrent->createRule(new CreateRuleCommand($this->subject, 'country', 'EG', RuleEffectEnum::DENY));
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        IntegrationDatabase::clearRules($this->other);
    }

    /** @param array<string, string> $expected */
    #[Test]
    #[DataProvider('concurrentChanges')]
    public function aHostSnapshotNeverHidesANewerCommittedChange(string $change, string $isolation, array $expected): void
    {
        $this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
        $this->pdo->beginTransaction();
        // An ordinary read starts the REPEATABLE READ snapshot before the replacement.
        $this->management->inspectRules(new RuleCriteria($this->subject), new PageRequest());
        match ($change) {
            'effect' => $this->concurrent->updateRuleEffect(new UpdateRuleEffectCommand(new RuleIdentity('product', '1', 'country', 'EG'), RuleEffectEnum::ALLOW)),
            'replacement' => $this->concurrent->replaceDimensionRules($this->replacement(['SA' => RuleEffectEnum::ALLOW])),
            default => $this->concurrent->cleanupSubject(new CleanupSubjectCommand($this->subject)),
        };

        $this->management->replaceDimensionRules($this->replacement(['EG' => RuleEffectEnum::DENY, 'KW' => RuleEffectEnum::ALLOW]));
        $this->pdo->commit();

        self::assertSame($expected, $this->stored());
    }

    /** @return iterable<string, array{string, string, array<string, string>}> */
    public static function concurrentChanges(): iterable
    {
        $desired = ['EG' => 'deny/active', 'KW' => 'allow/active'];
        foreach (['REPEATABLE READ', 'READ COMMITTED'] as $isolation) {
            yield "effect, $isolation" => ['effect', $isolation, $desired];
            yield "replacement, $isolation" => ['replacement', $isolation, $desired + ['SA' => 'allow/inactive']];
            yield "cleanup, $isolation" => ['cleanup', $isolation, $desired];
        }
    }

    #[Test]
    public function replacementWaitsForARunningCommandAndThenAppliesTheWholeDesiredSet(): void
    {
        $this->concurrent->createRule(new CreateRuleCommand($this->subject, 'country', 'KW', RuleEffectEnum::ALLOW));
        $this->pdo->beginTransaction();
        $this->management->updateRuleEffect(new UpdateRuleEffectCommand(new RuleIdentity('product', '1', 'country', 'EG'), RuleEffectEnum::ALLOW));
        $this->management->deactivateRule(new DeactivateRuleCommand(new RuleIdentity('product', '1', 'country', 'KW')));

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../Support/ConcurrencyWorker.php', 'replace', 'product', '1', 'country', '[["EG","deny"],["KW","deny"]]'],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->waitForABlockedRulesStatement();
        $this->pdo->commit();
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process), (string) $output);
        self::assertSame(['EG' => 'deny/active', 'KW' => 'deny/active'], $this->stored());
    }

    /**
     * One Host transaction adds a Rule and changes a stored one while the
     * replacement waits for it. Every serial order either deactivates the new
     * Rule or keeps the Host's effect.
     */
    #[Test]
    #[DataProvider('concurrentMembershipChanges')]
    public function replacementNeverMissesARuleCommittedWithAChangeItSees(string $owner, string $isolation, string $value): void
    {
        $this->pdo->beginTransaction();
        $this->management->updateRuleEffect(new UpdateRuleEffectCommand(new RuleIdentity('product', '1', 'country', 'EG'), RuleEffectEnum::ALLOW));
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../Support/ConcurrencyWorker.php', 'replace-under', 'product', '1', 'country', '[["EG","deny"]]', $isolation, $owner],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->waitForABlockedRulesStatement();
        $this->management->createRule(new CreateRuleCommand($this->subject, 'country', $value, RuleEffectEnum::ALLOW));
        $this->pdo->commit();
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        self::assertSame(0, proc_close($process), (string) $output);
        $expected = ['EG' => 'deny/active', $value => 'allow/inactive'];
        ksort($expected);
        self::assertSame($expected, $this->stored());
    }

    /**
     * The value sorts before or after the Rule that the replacement waits for.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function concurrentMembershipChanges(): iterable
    {
        yield 'package transaction, REPEATABLE READ, earlier value' => ['package', 'REPEATABLE READ', 'AA'];
        yield 'package transaction, REPEATABLE READ, later value' => ['package', 'REPEATABLE READ', 'SA'];
        yield 'package transaction, READ COMMITTED, earlier value' => ['package', 'READ COMMITTED', 'AA'];
        yield 'package transaction, READ COMMITTED, later value' => ['package', 'READ COMMITTED', 'SA'];
        yield 'Host transaction, REPEATABLE READ, later value' => ['host', 'REPEATABLE READ', 'SA'];
        yield 'Host transaction, READ COMMITTED, earlier value' => ['host', 'READ COMMITTED', 'AA'];
        yield 'Host transaction, READ COMMITTED, later value' => ['host', 'READ COMMITTED', 'SA'];
    }

    #[Test]
    public function replacementsOfUnrelatedSubjectsDoNotBlockEachOther(): void
    {
        $first = new PdoRuleCommandRepository($this->pdo);
        $second = new PdoRuleCommandRepository($this->other);
        $subjects = [new Subject('product', '7'), new Subject('product', '8')];
        foreach ([$this->pdo, $this->other] as $connection) {
            $connection->exec('SET SESSION innodb_lock_wait_timeout = 1');
        }
        foreach ([[$this->pdo, $first], [$this->other, $second]] as [$connection, $repository]) {
            $repository->prepareReplacementTransaction();
            $connection->beginTransaction();
        }

        // Both replacements read an empty dimension before either one inserts.
        foreach ([[$first, $subjects[0]], [$second, $subjects[1]]] as [$repository, $subject]) {
            $repository->lockSubjectForMutation($subject);
            self::assertCount(0, $repository->lockAllForSubjectDimension($subject, 'country'));
        }
        $second->create(new CreateRuleCommand($subjects[1], 'country', 'EG', RuleEffectEnum::ALLOW));
        $first->create(new CreateRuleCommand($subjects[0], 'country', 'EG', RuleEffectEnum::ALLOW));
        $this->other->commit();
        $this->pdo->commit();

        self::assertSame(3, $this->ruleCount());
    }

    #[Test]
    public function replacementLeavesTheSessionIsolationUnchanged(): void
    {
        $this->management->replaceDimensionRules($this->replacement(['KW' => RuleEffectEnum::ALLOW]));

        $this->pdo->beginTransaction();
        self::assertCount(2, $this->management->inspectRules(new RuleCriteria($this->subject), new PageRequest())->data);
        $this->concurrent->createRule(new CreateRuleCommand($this->subject, 'country', 'SA', RuleEffectEnum::ALLOW));
        self::assertCount(2, $this->management->inspectRules(new RuleCriteria($this->subject), new PageRequest())->data);
        $this->pdo->commit();
    }

    #[Test]
    public function aDeadlockInAHostTransactionReportsThatItsWorkIsLost(): void
    {
        $this->concurrent->createRule(new CreateRuleCommand(new Subject('product', '2'), 'country', 'EG', RuleEffectEnum::ALLOW));
        $earlierWork = new UpdateRuleEffectCommand(new RuleIdentity('product', '2', 'country', 'EG'), RuleEffectEnum::DENY);
        $this->pdo->beginTransaction();
        $this->management->updateRuleEffect($earlierWork);
        $process = proc_open([PHP_BINARY, __DIR__ . '/../Support/ConcurrencyWorker.php', 'cross-rule-deadlock'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        self::assertSame("LOCKED\n", fgets($pipes[1]));

        try {
            $this->management->replaceDimensionRules($this->replacement(['EG' => RuleEffectEnum::ALLOW]));
            self::fail('Expected the deadlock to end the Host transaction.');
        } catch (RuleConcurrencyConflictException $conflict) {
            self::assertTrue($conflict->transactionRolledBack());
            self::assertFalse($conflict->connectionDiscardRequired());
        }
        fclose($pipes[1]);
        self::assertSame(0, proc_close($process));

        // Only the other connection is used here. A live Host transaction would
        // still lock product/2 after its DENY, and NOWAIT would fail.
        $statement = $this->other->query(
            "SELECT `effect` FROM `maa_eligibility_rules` WHERE `subject_type` = 'product' AND `subject_id` = '2' "
            . "AND `dimension_key` = 'country' AND `dimension_value` = 'EG' FOR UPDATE NOWAIT",
        );
        self::assertInstanceOf(PDOStatement::class, $statement);
        self::assertSame('allow', $statement->fetchColumn());

        // The Host settles PDO before any other statement, then repeats all its work.
        self::assertTrue($this->pdo->inTransaction());
        $this->pdo->rollBack();
        $this->pdo->beginTransaction();
        $this->management->updateRuleEffect($earlierWork);
        $this->management->replaceDimensionRules($this->replacement(['EG' => RuleEffectEnum::ALLOW]));
        $this->pdo->commit();
        self::assertSame(['EG' => 'allow/active'], $this->stored());
        self::assertSame(RuleEffectEnum::DENY, $this->concurrent->inspectRule($earlierWork->identity)->effect);
    }

    /** @param array<string, RuleEffectEnum> $rules */
    private function replacement(array $rules): ReplaceDimensionRulesCommand
    {
        $desired = [];
        foreach ($rules as $value => $effect) {
            $desired[] = new DesiredRule($value, $effect);
        }

        return new ReplaceDimensionRulesCommand($this->subject, 'country', new DesiredRuleCollection(...$desired));
    }

    /** @return array<string, string> */
    private function stored(): array
    {
        $stored = [];
        foreach ($this->concurrent->inspectRules(new RuleCriteria($this->subject), new PageRequest())->data as $rule) {
            $stored[$rule->dimensionValue] = $rule->effect->value . '/' . $rule->lifecycle->value;
        }

        return $stored;
    }

    private function ruleCount(): int
    {
        $statement = $this->other->query('SELECT COUNT(*) FROM `maa_eligibility_rules`');
        self::assertInstanceOf(PDOStatement::class, $statement);
        $count = $statement->fetchColumn();
        self::assertIsInt($count);

        return $count;
    }

    private function waitForABlockedRulesStatement(): void
    {
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            self::assertLessThan($deadline, hrtime(true), 'The replacement did not reach the locked Rule.');
            usleep(50_000);
            $statement = $this->other->query(
                "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND TIME >= 1 AND INFO LIKE '%maa_eligibility_rules%'",
            );
            self::assertInstanceOf(PDOStatement::class, $statement);
            $blocked = $statement->fetchColumn();
        } while ($blocked !== 1);
    }
}
