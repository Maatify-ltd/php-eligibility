<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Integration;

use Closure;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Evaluation\ValueObject\Context;
use Maatify\Eligibility\Evaluation\ValueObject\ContextDimension;
use Maatify\Eligibility\Exception\InvalidPersistedRuleStateException;
use Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory;
use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\Command\DeactivateRuleCommand;
use Maatify\Eligibility\Management\Command\ReplaceDimensionRulesCommand;
use Maatify\Eligibility\Management\Criteria\ActiveDimensionKeysCriteria;
use Maatify\Eligibility\Management\Criteria\RuleCriteria;
use Maatify\Eligibility\Management\Criteria\RuleLifecycleSummaryCriteria;
use Maatify\Eligibility\Management\ValueObject\DesiredRule;
use Maatify\Eligibility\Management\ValueObject\DesiredRuleCollection;
use Maatify\Eligibility\Tests\Support\IntegrationDatabase;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\Eligibility\ValueObject\SubjectCollection;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** The Host can change the case of returned column names with PDO::ATTR_CASE. */
final class PdoColumnCaseIntegrationTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = IntegrationDatabase::connect();
        IntegrationDatabase::applySchema();
        IntegrationDatabase::clearRules($this->pdo);

        $management = (new PdoEligibilityRuntimeFactory($this->pdo))->createManagementService();
        $management->createRule(new CreateRuleCommand(self::subject(), 'country', 'EG', RuleEffectEnum::ALLOW));
        $management->createRule(new CreateRuleCommand(self::subject(), 'country', 'FR', RuleEffectEnum::DENY));
        $management->createRule(new CreateRuleCommand(self::subject(), 'plan', 'pro', RuleEffectEnum::ALLOW));
        $management->deactivateRule(new DeactivateRuleCommand(new RuleIdentity('product', 'column-case', 'plan', 'pro')));
    }

    protected function tearDown(): void
    {
        IntegrationDatabase::clearRules($this->pdo);
    }

    /** @param Closure(PdoEligibilityRuntimeFactory): mixed $read */
    #[Test]
    #[DataProvider('reads')]
    public function aReadReturnsTheSameResultInEveryColumnCase(int $case, Closure $read): void
    {
        $expected = $read(new PdoEligibilityRuntimeFactory($this->pdo));
        $connection = IntegrationDatabase::connect();
        $connection->setAttribute(PDO::ATTR_CASE, $case);

        self::assertEquals($expected, $read(new PdoEligibilityRuntimeFactory($connection)));
        self::assertSame($case, $connection->getAttribute(PDO::ATTR_CASE));
    }

    /** @return iterable<string, array{int, Closure(PdoEligibilityRuntimeFactory): mixed}> */
    public static function reads(): iterable
    {
        $context = new Context(ContextDimension::fromStrings('country', 'EG'));
        $reads = [
            'decide' => static fn(PdoEligibilityRuntimeFactory $factory): mixed => $factory->createEvaluationService()
                ->decide(self::subject(), $context),
            'decideMany' => static fn(PdoEligibilityRuntimeFactory $factory): mixed => $factory->createEvaluationService()
                ->decideMany(new SubjectCollection(self::subject()), $context),
            'inspectRule' => static fn(PdoEligibilityRuntimeFactory $factory): mixed => $factory->createManagementService()
                ->inspectRule(new RuleIdentity('product', 'column-case', 'country', 'EG')),
            'inspectRules' => static fn(PdoEligibilityRuntimeFactory $factory): mixed => $factory->createManagementService()
                ->inspectRules(new RuleCriteria(self::subject()), new PageRequest(1, 20)),
            'inspectActiveDimensionKeys' => static fn(PdoEligibilityRuntimeFactory $factory): mixed => $factory->createManagementService()
                ->inspectActiveDimensionKeys(new ActiveDimensionKeysCriteria(self::subject()), new PageRequest(1, 20)),
            'inspectRuleLifecycleSummary' => static fn(PdoEligibilityRuntimeFactory $factory): mixed => $factory->createManagementService()
                ->inspectRuleLifecycleSummary(new RuleLifecycleSummaryCriteria(self::subject())),
        ];
        foreach (self::columnCases() as $name => [$case]) {
            foreach ($reads as $operation => $read) {
                yield $operation . ', ' . $name => [$case, $read];
            }
        }
    }

    #[Test]
    #[DataProvider('columnCases')]
    public function replacementStoresTheDesiredRulesInEveryColumnCase(int $case): void
    {
        $connection = IntegrationDatabase::connect();
        $connection->setAttribute(PDO::ATTR_CASE, $case);

        (new PdoEligibilityRuntimeFactory($connection))->createManagementService()->replaceDimensionRules(
            new ReplaceDimensionRulesCommand(self::subject(), 'country', new DesiredRuleCollection(
                new DesiredRule('EG', RuleEffectEnum::DENY),
                new DesiredRule('SA', RuleEffectEnum::ALLOW),
            )),
        );

        $stored = $this->pdo->query(
            "SELECT `dimension_value`, `effect` FROM `maa_eligibility_rules`"
            . " WHERE `dimension_key` = 'country' AND `lifecycle` = 'active' ORDER BY `dimension_value`",
        );
        self::assertNotFalse($stored);
        self::assertSame([['EG', 'deny'], ['SA', 'allow']], $stored->fetchAll(PDO::FETCH_NUM));
    }

    #[Test]
    #[DataProvider('columnCases')]
    public function malformedStateIsStillClassifiedInEveryColumnCase(int $case): void
    {
        $this->pdo->exec("UPDATE `maa_eligibility_rules` SET `effect` = 'ALLOW' WHERE `dimension_value` = 'EG'");
        $connection = IntegrationDatabase::connect();
        $connection->setAttribute(PDO::ATTR_CASE, $case);

        $this->expectException(InvalidPersistedRuleStateException::class);
        $this->expectExceptionMessage('Persisted column `effect` is invalid');
        (new PdoEligibilityRuntimeFactory($connection))->createManagementService()
            ->inspectRule(new RuleIdentity('product', 'column-case', 'country', 'EG'));
    }

    /** @return iterable<string, array{int}> */
    public static function columnCases(): iterable
    {
        yield 'natural' => [PDO::CASE_NATURAL];
        yield 'lower' => [PDO::CASE_LOWER];
        yield 'upper' => [PDO::CASE_UPPER];
    }

    private static function subject(): Subject
    {
        return new Subject('product', 'column-case');
    }
}
