<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use Closure;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Exception\InvalidPersistedRuleStateException;
use Maatify\Eligibility\Exception\RuleConcurrencyConflictException;
use Maatify\Eligibility\Exception\RuleMutationSettlementException;
use Maatify\Eligibility\Management\Command\CleanupSubjectCommand;
use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\Command\DeactivateRuleCommand;
use Maatify\Eligibility\Management\Command\ReactivateRuleCommand;
use Maatify\Eligibility\Management\Command\UpdateRuleEffectCommand;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleCommandRepository;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleManagementQuery;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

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
        $pdo->method('getAttribute')->willReturn('mysql');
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

    /**
     * The PDO double reports another driver, so this needs no second PDO
     * driver. It proves the refusal type and that no SQL is sent. The shared
     * attempt also refuses a PDO subclass, so the double does not isolate
     * which of the two conditions it named.
     */
    #[Test]
    #[DataProvider('singleRuleCommands')]
    public function anotherDriverIsRefusedByTheSharedContractWithoutSendingSql(Closure $command): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('getAttribute')->willReturnCallback(
            static fn(int $attribute): ?string => $attribute === PDO::ATTR_DRIVER_NAME ? 'other' : null,
        );
        foreach (['prepare', 'query', 'exec', 'beginTransaction'] as $method) {
            $pdo->expects(self::never())->method($method);
        }

        $this->expectException(InvalidTransactionConfigurationException::class);
        $this->expectExceptionMessage('pdo_mysql');
        $command(new PdoRuleCommandRepository($pdo), new RuleIdentity('product', '150', 'country', 'EG'));
    }

    /** @return iterable<string, array{Closure(PdoRuleCommandRepository, RuleIdentity): bool}> */
    public static function singleRuleCommands(): iterable
    {
        yield 'effect' => [static fn(PdoRuleCommandRepository $repository, RuleIdentity $identity): bool => $repository->updateEffect(new UpdateRuleEffectCommand($identity, RuleEffectEnum::DENY))];
        yield 'deactivate' => [static fn(PdoRuleCommandRepository $repository, RuleIdentity $identity): bool => $repository->deactivate(new DeactivateRuleCommand($identity))];
        yield 'reactivate' => [static fn(PdoRuleCommandRepository $repository, RuleIdentity $identity): bool => $repository->reactivate(new ReactivateRuleCommand($identity))];
    }

    /**
     * The connection fails in the default-database lookup, before the shared
     * attempt exists and can issue a receipt.
     *
     * @param class-string<Throwable> $expected
     */
    #[Test]
    #[DataProvider('lookupFailures')]
    public function onlyALostConnectionBeforeTheSharedAttemptIsUnconfirmed(string $sqlState, int $driverCode, string $expected): void
    {
        $evidence = [$sqlState, $driverCode, 'Fixture lookup failure'];
        $native = new PDOException('Fixture native lookup failure');
        $native->errorInfo = $evidence;
        foreach ([true, false] as $throws) {
            $pdo = $this->createStub(PDO::class);
            $pdo->method('getAttribute')->willReturn('mysql');
            $pdo->method('errorInfo')->willReturn($evidence);
            $prepare = $pdo->method('prepare');
            $throws ? $prepare->willThrowException($native) : $prepare->willReturn(false);

            try {
                (new PdoRuleCommandRepository($pdo))->deactivate(new DeactivateRuleCommand(new RuleIdentity('product', '150', 'country', 'EG')));
                self::fail('Expected the lookup failure.');
            } catch (Throwable $failure) {
                self::assertSame($expected, $failure::class);
                $cause = $failure instanceof PDOException ? $failure : $failure->getPrevious();
                self::assertInstanceOf(PDOException::class, $cause);
                self::assertSame($evidence, $cause->errorInfo);
                if ($throws) {
                    self::assertSame($native, $cause);
                }
            }
        }
    }

    /** @return iterable<string, array{string, int, class-string<Throwable>}> */
    public static function lookupFailures(): iterable
    {
        yield 'gone away' => ['HY000', 2006, RuleMutationSettlementException::class];
        yield 'extended lost connection' => ['HY000', 2055, RuleMutationSettlementException::class];
        yield 'communication link failure' => ['08S01', 1053, RuleMutationSettlementException::class];
        yield 'connection failure without a known code' => ['08006', 0, RuleMutationSettlementException::class];
        yield 'commands out of sync' => ['HY000', 2014, PDOException::class];
        yield 'access denied' => ['42000', 1044, PDOException::class];
        yield 'lock timeout' => ['HY000', 1205, RuleConcurrencyConflictException::class];
        yield 'deadlock' => ['40001', 1213, RuleConcurrencyConflictException::class];
        yield 'deadlock with a connection state' => ['08S01', 1213, RuleConcurrencyConflictException::class];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('replacementPreparations')]
    public function replacementRequestsReadCommittedOnlyWhereItIsAllowed(bool $hostTransaction, ?string $format, array $expected, string $valueColumn = 'Value'): void
    {
        $prepared = [];
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('errorCode')->willReturn('00000');
        $statement->method('fetchAll')->willReturn($format === null ? [] : [[strtolower($valueColumn) === $valueColumn ? 'variable_name' : 'Variable_name' => 'binlog_format', $valueColumn => $format]]);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn($hostTransaction);
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use (&$prepared, $statement): PDOStatement {
            $prepared[] = $sql;

            return $statement;
        });

        (new PdoRuleCommandRepository($pdo))->prepareReplacementTransaction();

        self::assertSame($expected, $prepared);
    }

    /** @return iterable<string, array{0: bool, 1: ?string, 2: list<string>, 3?: string}> */
    public static function replacementPreparations(): iterable
    {
        $lookup = "SHOW SESSION VARIABLES LIKE 'binlog_format'";
        $request = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
        yield 'Host transaction' => [true, 'ROW', []];
        yield 'row logging' => [false, 'ROW', [$lookup, $request]];
        yield 'variable removed by the server' => [false, null, [$lookup, $request]];
        yield 'statement logging' => [false, 'STATEMENT', [$lookup]];
        yield 'statement logging, PDO::CASE_LOWER' => [false, 'STATEMENT', [$lookup], 'value'];
        yield 'row logging, PDO::CASE_LOWER' => [false, 'ROW', [$lookup, $request], 'value'];
    }

    #[Test]
    public function aMissingColumnIsStillReportedWithUpperCaseNames(): void
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('bindValue')->willReturn(true);
        $statement->method('execute')->willReturn(true);
        $statement->method('errorCode')->willReturn('00000');
        $statement->method('fetchAll')->willReturn([[
            'SUBJECT_TYPE' => 'product',
            'SUBJECT_ID' => '150',
            'DIMENSION_KEY' => 'country',
            'DIMENSION_VALUE' => 'EG',
            'LIFECYCLE' => 'active',
        ]]);
        $pdo = $this->createStub(PDO::class);
        $pdo->method('prepare')->willReturn($statement);

        $this->expectException(InvalidPersistedRuleStateException::class);
        $this->expectExceptionMessage('Missing required persisted column `effect`.');
        (new PdoRuleManagementQuery($pdo))->findByIdentity(new RuleIdentity('product', '150', 'country', 'EG'));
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
