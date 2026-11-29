<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Integration;

use Maatify\Eligibility\Management\Command\CleanupSubjectCommand;
use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\Command\DeactivateRuleCommand;
use Maatify\Eligibility\Management\ValueObject\DesiredRule;
use Maatify\Eligibility\Management\ValueObject\DesiredRuleCollection;
use Maatify\Eligibility\Management\Command\ReplaceDimensionRulesCommand;
use Maatify\Eligibility\Management\Criteria\RuleCriteria;
use Maatify\Eligibility\Management\Criteria\RuleLifecycleSummaryCriteria;
use Maatify\Eligibility\Evaluation\Service\EligibilityEvaluationService;
use Maatify\Eligibility\Management\Service\EligibilityManagementService;
use Maatify\Eligibility\Evaluation\Enum\DecisionReasonEnum;
use Maatify\Eligibility\Exception\RuleNotFoundException;
use Maatify\Eligibility\Evaluation\Repository\Pdo\PdoActiveRuleReader;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleCommandRepository;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleManagementQuery;
use Maatify\Eligibility\ValueObject\Rule;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\Enum\RuleLifecycleEnum;
use Maatify\Eligibility\Tests\Support\FaultingRuleMutationRepository;
use Maatify\Eligibility\Tests\Support\IntegrationDatabase;
use Maatify\Eligibility\Evaluation\ValueObject\Context;
use Maatify\Eligibility\Evaluation\ValueObject\ContextDimension;
use Maatify\Eligibility\ValueObject\Subject;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Transaction\Repository\PdoSavepointTransactionRunner;
use PDO;
use PDOException;

final class EligibilityRuntimeIntegrationTest extends TestCase
{
    private PDO $pdo;

    private PdoRuleCommandRepository $repository;

    private PdoRuleManagementQuery $managementQuery;

    private PdoActiveRuleReader $activeRuleReader;

    private PdoSavepointTransactionRunner $transactionRunner;

    private EligibilityManagementService $management;

    private EligibilityEvaluationService $evaluation;

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        IntegrationDatabase::applySchema($this->pdo);
        IntegrationDatabase::clearRules($this->pdo);
        $this->repository = new PdoRuleCommandRepository($this->pdo);
        $this->managementQuery = new PdoRuleManagementQuery($this->pdo);
        $this->activeRuleReader = new PdoActiveRuleReader($this->pdo);
        $this->transactionRunner = new PdoSavepointTransactionRunner($this->pdo);
        $this->management = new EligibilityManagementService(
            $this->repository,
            $this->managementQuery,
            $this->repository,
            $this->transactionRunner,
        );
        $this->evaluation = new EligibilityEvaluationService($this->activeRuleReader);
    }

    protected function tearDown(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }

        IntegrationDatabase::clearRules($this->pdo);
        self::assertFalse($this->pdo->inTransaction());
    }

    #[Test]
    public function servicesEvaluateAndManageTheRealRuleBoundary(): void
    {
        $subject = new Subject('product', '150');
        $this->management->createRule(new CreateRuleCommand(
            $subject,
            'country',
            'EG',
            RuleEffectEnum::ALLOW,
        ));
        $this->management->createRule(new CreateRuleCommand(
            $subject,
            'customer_type',
            'blocked',
            RuleEffectEnum::DENY,
        ));

        $decision = $this->evaluation->decide($subject, new Context(
            ContextDimension::fromStrings('country', 'EG'),
            ContextDimension::fromStrings('customer_type', 'retail'),
        ));

        self::assertSame(DecisionReasonEnum::ELIGIBLE, $decision->reasonCode);
        self::assertSame(['country', 'customer_type'], array_map(
            static fn(\Maatify\Eligibility\Evaluation\ValueObject\DimensionOutcome $outcome): string => $outcome->dimensionKey,
            $decision->dimensionOutcomes->items(),
        ));

        $this->management->deactivateRule(new \Maatify\Eligibility\Management\Command\DeactivateRuleCommand(
            new RuleIdentity('product', '150', 'country', 'EG'),
        ));
        self::assertCount(2, $this->management->inspectRules(new RuleCriteria($subject), new PageRequest())->data);
        self::assertSame(DecisionReasonEnum::ELIGIBLE, $this->evaluation->decide(
            $subject,
            new Context(ContextDimension::fromStrings('customer_type', 'retail')),
        )->reasonCode);
    }

    #[Test]
    public function replacementUsesCompleteUnboundedDimensionStateAndIsIdempotent(): void
    {
        $subject = new Subject('bulk', '500');
        $otherSubject = new Subject('bulk', '501');
        $otherDimension = 'customer_type';

        for ($index = 0; $index <= 500; $index++) {
            $value = sprintf('v%03d', $index);
            $this->repository->create(new CreateRuleCommand(
                $subject,
                'country',
                $value,
                RuleEffectEnum::ALLOW,
            ));
        }
        $this->repository->create(new CreateRuleCommand(
            $subject,
            $otherDimension,
            'retail',
            RuleEffectEnum::ALLOW,
        ));
        $this->repository->create(new CreateRuleCommand(
            $otherSubject,
            'country',
            'EG',
            RuleEffectEnum::DENY,
        ));

        $replacement = new ReplaceDimensionRulesCommand(
            $subject,
            'country',
            new DesiredRuleCollection(
                new DesiredRule('v000', RuleEffectEnum::DENY),
                new DesiredRule('new', RuleEffectEnum::ALLOW),
            ),
        );
        $this->management->replaceDimensionRules($replacement);
        $this->management->replaceDimensionRules($replacement);

        self::assertSame(['total' => 502, 'active' => 2, 'inactive' => 500], $this->stateCounts($subject, 'country'));
        self::assertSame(['total' => 1, 'active' => 1, 'inactive' => 0], $this->stateCounts($subject, $otherDimension));
        self::assertSame(['total' => 1, 'active' => 1, 'inactive' => 0], $this->stateCounts($otherSubject, 'country'));
        self::assertSame(RuleLifecycleEnum::INACTIVE, $this->managementQuery->findByIdentity(
            new RuleIdentity('bulk', '500', 'country', 'v500'),
        )?->lifecycle);
        self::assertSame(RuleEffectEnum::DENY, $this->managementQuery->findByIdentity(
            new RuleIdentity('bulk', '500', 'country', 'v000'),
        )?->effect);

        $summary = $this->management->inspectRuleLifecycleSummary(new RuleLifecycleSummaryCriteria($subject, 'country'));
        self::assertSame(502, $summary->totalRules);
        self::assertSame(2, $summary->activeRules);
        self::assertSame(500, $summary->inactiveRules);

        $expectedIdentities = ['new'];
        for ($index = 0; $index <= 500; $index++) {
            $expectedIdentities[] = sprintf('v%03d', $index);
        }
        sort($expectedIdentities, SORT_STRING);

        $observedIdentities = [];
        $page = 1;
        do {
            $pageResult = $this->management->inspectRules(
                new RuleCriteria($subject, 'country'),
                new PageRequest(page: $page, perPage: 50),
            );
            self::assertSame(503, $pageResult->total);
            self::assertSame(502, $pageResult->filtered);
            foreach ($pageResult->data as $rule) {
                $observedIdentities[] = $rule->dimensionValue;
            }
            $page++;
        } while ($pageResult->hasNext);

        self::assertSame(502, count($observedIdentities));
        self::assertSame(502, count(array_unique($observedIdentities)));
        $sortedObserved = $observedIdentities;
        sort($sortedObserved, SORT_STRING);
        self::assertSame($expectedIdentities, $sortedObserved);
    }

    #[Test]
    public function realReplacementReactivatesExistingRulesAndEmptyReplacementDeactivatesWithoutDeleting(): void
    {
        $subject = new Subject('product', '150');
        $otherSubject = new Subject('product', '151');

        $eg = $this->management->createRule(new CreateRuleCommand(
            $subject,
            'country',
            'EG',
            RuleEffectEnum::ALLOW,
        ));
        $sa = $this->management->createRule(new CreateRuleCommand(
            $subject,
            'country',
            'SA',
            RuleEffectEnum::ALLOW,
        ));
        $kw = $this->management->createRule(new CreateRuleCommand(
            $subject,
            'country',
            'KW',
            RuleEffectEnum::DENY,
        ));
        $this->management->deactivateRule(new DeactivateRuleCommand($kw->naturalIdentity()));
        $this->management->createRule(new CreateRuleCommand(
            $subject,
            'customer_type',
            'retail',
            RuleEffectEnum::ALLOW,
        ));
        $this->management->createRule(new CreateRuleCommand(
            $otherSubject,
            'country',
            'EG',
            RuleEffectEnum::DENY,
        ));

        $replacement = $this->replacement(
            $subject,
            new DesiredRule('EG', RuleEffectEnum::DENY),
            new DesiredRule('KW', RuleEffectEnum::ALLOW),
            new DesiredRule('QA', RuleEffectEnum::ALLOW),
        );
        $this->management->replaceDimensionRules($replacement);
        $this->management->replaceDimensionRules($replacement);

        self::assertSame(['total' => 4, 'active' => 3, 'inactive' => 1], $this->stateCounts($subject, 'country'));
        $foundEg = $this->managementQuery->findByIdentity($eg->naturalIdentity());
        $foundSa = $this->managementQuery->findByIdentity($sa->naturalIdentity());
        $foundKw = $this->managementQuery->findByIdentity($kw->naturalIdentity());
        self::assertNotNull($foundEg);
        self::assertNotNull($foundSa);
        self::assertNotNull($foundKw);
        self::assertSame(RuleEffectEnum::DENY, $foundEg->effect);
        self::assertSame(RuleLifecycleEnum::INACTIVE, $foundSa->lifecycle);
        self::assertSame(RuleEffectEnum::ALLOW, $foundKw->effect);
        self::assertSame(RuleLifecycleEnum::ACTIVE, $foundKw->lifecycle);
        self::assertSame(['total' => 1, 'active' => 1, 'inactive' => 0], $this->stateCounts($subject, 'customer_type'));
        self::assertSame(['total' => 1, 'active' => 1, 'inactive' => 0], $this->stateCounts($otherSubject, 'country'));

        $this->management->replaceDimensionRules($this->replacement($subject));
        $this->management->replaceDimensionRules($this->replacement($subject));

        self::assertSame(['total' => 4, 'active' => 0, 'inactive' => 4], $this->stateCounts($subject, 'country'));
        $foundKwAfterEmpty = $this->managementQuery->findByIdentity($kw->naturalIdentity());
        self::assertNotNull($foundKwAfterEmpty);
        self::assertSame(RuleEffectEnum::ALLOW, $foundKwAfterEmpty->effect);
        self::assertSame(DecisionReasonEnum::ELIGIBLE, $this->evaluation->decide(
            $subject,
            new Context(
                ContextDimension::fromStrings('country', 'EG'),
                ContextDimension::fromStrings('customer_type', 'retail'),
            ),
        )->reasonCode);
    }

    #[Test]
    public function packageAndHostTransactionOwnershipControlDurability(): void
    {
        $subject = new Subject('product', '150');
        $otherConnection = IntegrationDatabase::connect();
        try {
            $command = $this->replacement($subject, new DesiredRule('EG', RuleEffectEnum::ALLOW));
            $this->management->replaceDimensionRules($command);
            self::assertFalse($this->pdo->inTransaction());
            self::assertSame(['total' => 1, 'active' => 1, 'inactive' => 0], $this->stateCounts($subject, 'country'));

            $this->pdo->beginTransaction();
            $this->management->replaceDimensionRules($this->replacement(
                $subject,
                new DesiredRule('SA', RuleEffectEnum::DENY),
            ));
            self::assertTrue($this->pdo->inTransaction());
            self::assertSame(1, $this->countRows($otherConnection, $subject, 'country', 'EG', 'active'));
            self::assertSame(0, $this->countRows($otherConnection, $subject, 'country', 'SA', 'active'));
            $this->pdo->commit();
            self::assertSame(1, $this->countRows($otherConnection, $subject, 'country', 'SA', 'active'));

            $this->pdo->beginTransaction();
            $this->management->replaceDimensionRules($this->replacement(
                $subject,
                new DesiredRule('KW', RuleEffectEnum::ALLOW),
            ));
            self::assertSame(1, $this->countRows($this->pdo, $subject, 'country', 'KW', 'active'));
            $uncommittedVisibility = $this->countRows($otherConnection, $subject, 'country', 'KW', 'active');
            self::assertSame(0, $uncommittedVisibility);
            $this->pdo->rollBack();
            $discardedVisibility = $this->countRows($otherConnection, $subject, 'country', 'KW', 'active');
            self::assertSame(0, $discardedVisibility);
            self::assertSame(1, $this->countRows($otherConnection, $subject, 'country', 'SA', 'active'));
        } finally {
            if ($otherConnection->inTransaction()) {
                $otherConnection->rollBack();
            }
        }
    }

    #[Test]
    public function realBoundaryFailureRollsBackTheCompleteReplacementAndKeepsOriginalThrowable(): void
    {
        $subject = new Subject('product', '150');
        $this->repository->create(new CreateRuleCommand(
            $subject,
            'country',
            'EG',
            RuleEffectEnum::ALLOW,
        ));
        $failure = new \RuntimeException('real-boundary injected failure');
        $faultingRepository = new FaultingRuleMutationRepository($this->repository, $failure);
        $service = new EligibilityManagementService(
            $faultingRepository,
            $this->managementQuery,
            $faultingRepository,
            $this->transactionRunner,
        );

        try {
            $service->replaceDimensionRules(new ReplaceDimensionRulesCommand(
                $subject,
                'country',
                new DesiredRuleCollection(
                    new DesiredRule('EG', RuleEffectEnum::DENY),
                    new DesiredRule('SA', RuleEffectEnum::ALLOW),
                ),
            ));
            self::fail('Expected the injected real-boundary failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }

        $eg = $this->managementQuery->findByIdentity(new RuleIdentity('product', '150', 'country', 'EG'));
        self::assertNotNull($eg);
        self::assertSame(RuleEffectEnum::ALLOW, $eg->effect);
        self::assertNull($this->managementQuery->findByIdentity(new RuleIdentity('product', '150', 'country', 'SA')));
        self::assertFalse($this->pdo->inTransaction());
    }

    #[Test]
    public function outerHostFailureRollsBackOnlyReplacementAndPreservesHostWork(): void
    {
        $subject = new Subject('product', '150');
        $otherConnection = IntegrationDatabase::connect();
        $this->repository->create(new CreateRuleCommand(
            $subject,
            'country',
            'EG',
            RuleEffectEnum::ALLOW,
        ));
        $failure = new \RuntimeException('real outer-boundary injected failure');
        $faultingRepository = new FaultingRuleMutationRepository($this->repository, $failure);
        $service = new EligibilityManagementService(
            $faultingRepository,
            $this->managementQuery,
            $faultingRepository,
            $this->transactionRunner,
        );

        try {
            $this->pdo->beginTransaction();
            $this->insertHostPriorWork();

            try {
                $service->replaceDimensionRules($this->replacement(
                    $subject,
                    new DesiredRule('EG', RuleEffectEnum::DENY),
                    new DesiredRule('SA', RuleEffectEnum::ALLOW),
                ));
                self::fail('Expected the injected outer-boundary failure.');
            } catch (\RuntimeException $exception) {
                self::assertSame($failure, $exception);
            }

            self::assertTrue($this->pdo->inTransaction());
            self::assertSame(['total' => 1, 'active' => 1, 'inactive' => 0], $this->stateCounts($subject, 'country'));
            self::assertSame(1, $this->countRows($this->pdo, $subject, 'country', 'EG', 'active'));
            self::assertSame(0, $this->countRows($this->pdo, $subject, 'country', 'SA', 'active'));
            self::assertSame(1, $this->countHostPriorWork($this->pdo));

            $this->pdo->commit();
            self::assertFalse($this->pdo->inTransaction());
            self::assertSame(1, $this->countHostPriorWork($otherConnection));
            self::assertSame(1, $this->countRows($otherConnection, $subject, 'country', 'EG', 'active'));
            self::assertSame(0, $this->countRows($otherConnection, $subject, 'country', 'SA', 'active'));
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($otherConnection->inTransaction()) {
                $otherConnection->rollBack();
            }
        }
    }

    #[Test]
    public function driverFailureRollsBackReplacementWithoutSettlingTheHostTransaction(): void
    {
        $subject = new Subject('product', '150');
        $identity = new RuleIdentity('product', '150', 'country', 'EG');
        $observer = IntegrationDatabase::connect();
        $this->management->createRule(new CreateRuleCommand($subject, 'country', 'EG', RuleEffectEnum::ALLOW));
        $this->pdo->exec(
            'ALTER TABLE maa_eligibility_rules ADD CONSTRAINT eligibility_test_fail_insert '
            . "CHECK (dimension_value <> 'SA')",
        );

        try {
            $this->pdo->beginTransaction();
            $this->insertHostPriorWork();

            try {
                $this->management->replaceDimensionRules($this->replacement(
                    $subject,
                    new DesiredRule('EG', RuleEffectEnum::DENY),
                    new DesiredRule('SA', RuleEffectEnum::ALLOW),
                ));
                self::fail('Expected the database to reject the replacement insert.');
            } catch (PDOException $failure) {
                self::assertStringContainsString('eligibility_test_fail_insert', $failure->getMessage());
            }

            self::assertTrue($this->pdo->inTransaction());
            self::assertSame(RuleEffectEnum::ALLOW, $this->management->inspectRule($identity)->effect);
            self::assertSame(['total' => 1, 'active' => 1, 'inactive' => 0], $this->stateCounts($subject, 'country'));
            self::assertSame(1, $this->countHostPriorWork($this->pdo));
            self::assertSame(0, $this->countHostPriorWork($observer));

            $this->pdo->commit();
            self::assertSame(1, $this->countHostPriorWork($observer));
            self::assertSame(0, $this->countRows($observer, $subject, 'country', 'SA', 'active'));
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->pdo->exec('ALTER TABLE maa_eligibility_rules DROP CONSTRAINT eligibility_test_fail_insert');
        }
    }

    #[Test]
    public function outerCleanupFailureRollsBackRulesAndCoordinationToSavepoint(): void
    {
        $subject = new Subject('product', '150');
        $this->management->replaceDimensionRules($this->replacement(
            $subject,
            new DesiredRule('EG', RuleEffectEnum::ALLOW),
        ));
        self::assertSame(1, $this->countCoordinationRows($subject));

        $failure = new \RuntimeException('real cleanup coordination failure');
        $faultingRepository = new FaultingRuleMutationRepository(
            $this->repository,
            new \RuntimeException('unused create failure'),
            $failure,
        );
        $service = new EligibilityManagementService(
            $faultingRepository,
            $this->managementQuery,
            $faultingRepository,
            $this->transactionRunner,
        );
        $this->pdo->beginTransaction();

        try {
            $service->cleanupSubject(new CleanupSubjectCommand($subject));
            self::fail('Expected the injected cleanup failure.');
        } catch (\RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertTrue($this->pdo->inTransaction());
        self::assertSame(['total' => 1, 'active' => 1, 'inactive' => 0], $this->stateCounts($subject, 'country'));
        self::assertSame(1, $this->countCoordinationRows($subject));
        $this->pdo->commit();
        self::assertFalse($this->pdo->inTransaction());
        self::assertSame(1, $this->countCoordinationRows($subject));
    }

    #[Test]
    public function managementCleanupPhysicallyRemovesRulesAndCoordinationRows(): void
    {
        $subject = new Subject('product', '150');
        $otherSubject = new Subject('product', '151');
        $this->management->replaceDimensionRules($this->replacement(
            $subject,
            new DesiredRule('EG', RuleEffectEnum::ALLOW),
        ));
        $this->management->replaceDimensionRules($this->replacement(
            $otherSubject,
            new DesiredRule('EG', RuleEffectEnum::DENY),
        ));
        $this->management->cleanupSubject(new CleanupSubjectCommand($subject));
        $this->management->cleanupSubject(new CleanupSubjectCommand($subject));

        self::assertCount(0, $this->management->inspectRules(new RuleCriteria($subject), new PageRequest())->data);
        self::assertSame(0, $this->countCoordinationRows($subject));
        self::assertCount(1, $this->management->inspectRules(new RuleCriteria($otherSubject), new PageRequest())->data);
        self::assertSame(1, $this->countCoordinationRows($otherSubject));
    }

    private function replacement(Subject $subject, DesiredRule ...$desiredRules): ReplaceDimensionRulesCommand
    {
        return new ReplaceDimensionRulesCommand(
            $subject,
            'country',
            new DesiredRuleCollection(...$desiredRules),
        );
    }

    /** @return array{total: int, active: int, inactive: int} */
    private function stateCounts(Subject $subject, string $dimension): array
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) AS `total`, '
            . 'SUM(CASE WHEN `lifecycle` = ? THEN 1 ELSE 0 END) AS `active`, '
            . 'SUM(CASE WHEN `lifecycle` = ? THEN 1 ELSE 0 END) AS `inactive` '
            . 'FROM `maa_eligibility_rules` WHERE `subject_type` = ? AND `subject_id` = ? AND `dimension_key` = ?',
        );
        $statement->execute([
            RuleLifecycleEnum::ACTIVE->value,
            RuleLifecycleEnum::INACTIVE->value,
            $subject->subjectType,
            $subject->subjectId,
            $dimension,
        ]);
        /** @var array<string, mixed>|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            self::fail('Could not read replacement state counts.');
        }

        return [
            'total' => $this->integerColumn($row, 'total'),
            'active' => $this->integerColumn($row, 'active'),
            'inactive' => $this->integerColumn($row, 'inactive'),
        ];
    }

    /** @param array<string, mixed> $row */
    private function integerColumn(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }

        self::fail(sprintf('Expected numeric column %s.', $column));
    }

    private function countRows(PDO $pdo, Subject $subject, string $dimension, string $value, string $lifecycle): int
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM `maa_eligibility_rules` '
            . 'WHERE `subject_type` = ? AND `subject_id` = ? AND `dimension_key` = ? '
            . 'AND `dimension_value` = ? AND `lifecycle` = ?',
        );
        $statement->execute([
            $subject->subjectType,
            $subject->subjectId,
            $dimension,
            $value,
            $lifecycle,
        ]);

        return (int) $statement->fetchColumn();
    }

    private function insertHostPriorWork(): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO `maa_eligibility_rules` '
            . '(`subject_type`, `subject_id`, `dimension_key`, `dimension_value`, `effect`, `lifecycle`) '
            . 'VALUES (?, ?, ?, ?, ?, ?)',
        );
        $statement->execute(['host', 'prior', 'host_probe', 'write', 'allow', 'active']);
    }

    private function countHostPriorWork(PDO $pdo): int
    {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM `maa_eligibility_rules` '
            . 'WHERE `subject_type` = ? AND `subject_id` = ? AND `dimension_key` = ? AND `dimension_value` = ?',
        );
        $statement->execute(['host', 'prior', 'host_probe', 'write']);

        return (int) $statement->fetchColumn();
    }

    private function countCoordinationRows(Subject $subject, ?PDO $pdo = null): int
    {
        $connection = $pdo ?? $this->pdo;
        $statement = $connection->prepare(
            'SELECT COUNT(*) FROM `maa_eligibility_subject_locks` '
            . 'WHERE `subject_type` = ? AND `subject_id` = ?',
        );
        $statement->execute([$subject->subjectType, $subject->subjectId]);

        return (int) $statement->fetchColumn();
    }
}
