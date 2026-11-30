<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory;
use Maatify\Eligibility\Management\Command\CleanupSubjectCommand;
use Maatify\Eligibility\Management\Command\ReplaceDimensionRulesCommand;
use Maatify\Eligibility\Management\Service\EligibilityManagementServiceInterface;
use Maatify\Eligibility\Management\ValueObject\DesiredRule;
use Maatify\Eligibility\Management\ValueObject\DesiredRuleCollection;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Replacement and Subject cleanup run inside the shared Persistence savepoint
 * runner. When PDO reports a failed savepoint statement through its return
 * value, as in PDO::ERRMODE_SILENT or PDO::ERRMODE_WARNING, the operation fails
 * with the shared TransactionExecutionException before any Eligibility
 * statement runs; it is not converted into a PDOException.
 */
final class TransactionControlFailureBoundaryTest extends TestCase
{
    /** @return iterable<string, array{callable(EligibilityManagementServiceInterface): void}> */
    public static function operations(): iterable
    {
        $subject = new Subject('product', '150');

        yield 'replace dimension rules' => [static function (EligibilityManagementServiceInterface $management) use ($subject): void {
            $management->replaceDimensionRules(new ReplaceDimensionRulesCommand(
                $subject,
                'country',
                new DesiredRuleCollection(new DesiredRule('EG', RuleEffectEnum::ALLOW)),
            ));
        }];
        yield 'cleanup subject' => [static function (EligibilityManagementServiceInterface $management) use ($subject): void {
            $management->cleanupSubject(new CleanupSubjectCommand($subject));
        }];
    }

    /**
     * @param callable(EligibilityManagementServiceInterface): void $operation
     */
    #[Test]
    #[DataProvider('operations')]
    public function reportedSavepointFailureSurfacesTheSharedTransactionException(callable $operation): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('exec')
            ->with(self::stringStartsWith('SAVEPOINT '))
            ->willReturn(false);
        $pdo->expects(self::never())->method('prepare');
        $management = (new PdoEligibilityRuntimeFactory($pdo))->createManagementService();

        try {
            $operation($management);
            self::fail('The operation must not report success after a failed savepoint statement.');
        } catch (TransactionExecutionException $failure) {
            self::assertSame('PDO transaction control statement failed.', $failure->getMessage());
        }
    }
}
