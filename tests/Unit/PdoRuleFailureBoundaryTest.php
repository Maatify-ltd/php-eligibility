<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Exception\RuleConcurrencyConflictException;
use Maatify\Eligibility\Management\Command\CleanupSubjectCommand;
use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\Command\UpdateRuleEffectCommand;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleCommandRepository;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleManagementQuery;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\ValueObject\Subject;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PdoRuleFailureBoundaryTest extends TestCase
{
    #[Test]
    #[DataProvider('operations')]
    public function aReportedStorageFailureCannotBecomeAnAbsentRule(string $operation, string $sqlState, int $driverCode): void
    {
        $failure = [$sqlState, $driverCode, 'Fixture driver failure in ' . $operation];
        $pdo = $this->createMock(PDO::class);
        $statement = $this->createMock(PDOStatement::class);
        $pdo->expects(self::once())
            ->method('prepare')->willReturn($operation === 'prepare' ? false : $statement);
        $pdo->expects($operation === 'prepare' ? self::once() : self::never())
            ->method('errorInfo')->willReturn($failure);
        $statement->expects($operation === 'prepare' ? self::never() : self::once())
            ->method('errorInfo')->willReturn($failure);
        $bindings = match ($operation) {
            'prepare' => 0,
            'bind' => 1,
            default => 4,
        };
        $statement->expects(self::exactly($bindings))
            ->method('bindValue')->willReturn($operation !== 'bind');
        $statement->expects($operation === 'prepare' || $operation === 'bind' ? self::never() : self::once())
            ->method('execute')->willReturn($operation !== 'execute');
        $statement->expects($operation === 'fetch' ? self::once() : self::never())
            ->method('fetchAll')->willReturn([]);
        $statement->expects($operation === 'fetch' ? self::once() : self::never())
            ->method('errorCode')->willReturn($sqlState);

        try {
            $query = new PdoRuleManagementQuery($pdo);
            $query->findByIdentity(new RuleIdentity('product', '150', 'country', 'EG'));
            self::fail('Expected a PDO failure instead of an absent rule.');
        } catch (PDOException $exception) {
            self::assertSame($failure, $exception->errorInfo);
        }
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function operations(): iterable
    {
        yield 'prepare' => ['prepare', '42S02', 1146];
        yield 'bind' => ['bind', 'HY093', 0];
        yield 'execute' => ['execute', 'HY000', 2006];
        yield 'fetch' => ['fetch', '08S01', 2013];
    }

    #[Test]
    public function aSuccessfulEmptyReadReturnsAnAbsentRule(): void
    {
        $pdo = $this->createMock(PDO::class);
        $statement = $this->createMock(PDOStatement::class);
        $pdo->expects(self::once())->method('prepare')->willReturn($statement);
        $pdo->expects(self::never())->method('errorInfo');
        $statement->expects(self::exactly(4))->method('bindValue')->willReturn(true);
        $statement->expects(self::once())->method('execute')->willReturn(true);
        $statement->expects(self::once())->method('fetchAll')->willReturn([]);
        $statement->expects(self::once())->method('errorCode')->willReturn('00000');
        $statement->expects(self::never())->method('errorInfo');

        $query = new PdoRuleManagementQuery($pdo);
        self::assertNull($query->findByIdentity(new RuleIdentity('product', '150', 'country', 'EG')));
    }

    #[Test]
    #[DataProvider('mutationPrepareFailures')]
    public function mutationPreparePreservesTheTypedConflict(string $operation, int $driverCode, bool $throws): void
    {
        $driverEvidence = ['HY000', $driverCode, 'Fixture lock failure during statement preparation'];
        $nativeFailure = new PDOException('Fixture native prepare failure');
        $nativeFailure->errorInfo = $driverEvidence;
        $pdo = $this->createStub(PDO::class);
        $pdo->method('errorInfo')->willReturn($driverEvidence);
        $prepare = $pdo->method('prepare');
        if ($throws) {
            $prepare->willThrowException($nativeFailure);
        } else {
            $prepare->willReturn(false);
        }
        $repository = new PdoRuleCommandRepository($pdo);
        $subject = new Subject('product', '150');
        $identity = new RuleIdentity('product', '150', 'country', 'EG');

        try {
            match ($operation) {
                'create' => $repository->create(new CreateRuleCommand($subject, 'country', 'EG', RuleEffectEnum::ALLOW)),
                'default database lookup' => $repository->updateEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY)),
                'cleanup' => $repository->cleanupSubject(new CleanupSubjectCommand($subject)),
                'replacement preparation' => $repository->prepareReplacementTransaction(),
                'lock' => $repository->lockSubjectForMutation($subject),
                'delete coordination' => $repository->deleteSubjectCoordination($subject),
                default => self::fail('Unknown mutation fixture case.'),
            };
            self::fail('Expected a typed conflict when preparing the mutation.');
        } catch (RuleConcurrencyConflictException $exception) {
            $driverFailure = $exception->getPrevious();
            self::assertInstanceOf(PDOException::class, $driverFailure);
            self::assertSame($driverEvidence, $driverFailure->errorInfo);
            if ($throws) {
                self::assertSame($nativeFailure, $driverFailure);
            }
        }
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function mutationPrepareFailures(): iterable
    {
        foreach (['create', 'default database lookup', 'cleanup', 'replacement preparation', 'lock', 'delete coordination'] as $operation) {
            yield "$operation native exception" => [$operation, 1213, true];
            yield "$operation false return" => [$operation, 1205, false];
        }
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('replacementPreparations')]
    public function replacementRequestsReadCommittedOnlyWhereItIsAllowed(bool $hostTransaction, ?string $format, array $expected): void
    {
        $prepared = [];
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('errorCode')->willReturn('00000');
        $statement->method('fetchAll')->willReturn($format === null ? [] : [['Variable_name' => 'binlog_format', 'Value' => $format]]);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn($hostTransaction);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$prepared, $statement): PDOStatement {
            $prepared[] = $sql;

            return $statement;
        });

        (new PdoRuleCommandRepository($pdo))->prepareReplacementTransaction();

        self::assertSame($expected, $prepared);
    }

    /** @return iterable<string, array{bool, ?string, list<string>}> */
    public static function replacementPreparations(): iterable
    {
        $lookup = "SHOW SESSION VARIABLES LIKE 'binlog_format'";
        $request = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
        yield 'Host transaction' => [true, 'ROW', []];
        yield 'row logging' => [false, 'ROW', [$lookup, $request]];
        yield 'variable removed by the server' => [false, null, [$lookup, $request]];
        yield 'statement logging' => [false, 'STATEMENT', [$lookup]];
    }

    #[Test]
    public function unclassifiedNativeMutationPrepareFailurePropagatesByIdentity(): void
    {
        $nativeFailure = new PDOException('Fixture native prepare failure');
        $nativeFailure->errorInfo = ['42S02', 1146, 'Fixture table missing'];
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willThrowException($nativeFailure);

        try {
            $repository = new PdoRuleCommandRepository($pdo);
            $repository->create(new CreateRuleCommand(new Subject('product', '150'), 'country', 'EG', RuleEffectEnum::ALLOW));
            self::fail('Expected the unknown PDO failure.');
        } catch (PDOException $exception) {
            self::assertSame($nativeFailure, $exception);
        }
    }

    #[Test]
    public function aNativePdoExceptionIsPropagatedByIdentity(): void
    {
        $pdo = $this->createStub(PDO::class);
        $statement = $this->createStub(PDOStatement::class);
        $pdo->method('prepare')->willReturn($statement);
        $statement->method('bindValue')->willReturn(true);
        $native = new PDOException('Fixture native PDO exception');
        $statement->method('execute')->willThrowException($native);

        try {
            $query = new PdoRuleManagementQuery($pdo);
            $query->findByIdentity(new RuleIdentity('product', '150', 'country', 'EG'));
            self::fail('Expected the native PDO exception.');
        } catch (PDOException $exception) {
            self::assertSame($native, $exception);
        }
    }
}
