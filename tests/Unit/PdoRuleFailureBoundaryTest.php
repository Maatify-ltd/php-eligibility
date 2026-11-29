<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleManagementQuery;
use Maatify\Eligibility\ValueObject\RuleIdentity;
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
    public function aReportedStorageFailureCannotBecomeAnAbsentRule(string $operation): void
    {
        $failure = ['HY000', 2006, 'Fixture driver failure'];
        $pdo = $this->createStub(PDO::class);
        $statement = $this->createMock(PDOStatement::class);
        $pdo->method('prepare')->willReturn($operation === 'prepare' ? false : $statement);
        $pdo->method('errorInfo')->willReturn($failure);
        $statement->method('errorInfo')->willReturn($failure);
        $statement->expects($operation === 'prepare' || $operation === 'bind' ? self::never() : self::once())
            ->method('execute')->willReturn($operation !== 'execute');
        $statement->method('bindValue')->willReturn($operation !== 'bind');
        $statement->method('fetchAll')->willReturn([]);
        $statement->method('errorCode')->willReturn('HY000');

        try {
            $query = new PdoRuleManagementQuery($pdo);
            $query->findByIdentity(new RuleIdentity('product', '150', 'country', 'EG'));
            self::fail('Expected a PDO failure instead of an absent rule.');
        } catch (PDOException $exception) {
            self::assertSame($failure, $exception->errorInfo);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function operations(): iterable
    {
        yield 'prepare' => ['prepare'];
        yield 'bind' => ['bind'];
        yield 'execute' => ['execute'];
        yield 'fetch' => ['fetch'];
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
