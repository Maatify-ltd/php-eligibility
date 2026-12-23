<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use Maatify\Eligibility\Exception\InvalidPersistedRuleStateException;
use Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory;
use Maatify\Eligibility\Management\Criteria\RuleCriteria;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

final class PaginationFailureBoundaryTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function paginationFailures(): iterable
    {
        yield 'read failure' => [true];
        yield 'mapping failure' => [false];
    }

    #[Test]
    #[DataProvider('paginationFailures')]
    public function ruleInspectionAttemptsCursorCleanupWithoutReplacingTheFailure(bool $readFails): void
    {
        $pdo = $this->createStub(PDO::class);
        $data = $this->createMock(PDOStatement::class);
        $data->method('bindValue')->willReturn(true);
        $data->method('execute')->willReturn(true);
        $readFailure = new PDOException('Fixture page read failed.');
        if ($readFails) {
            $data->method('fetch')->willThrowException($readFailure);
        } else {
            $data->method('fetch')->willReturn(['subject_type' => null]);
        }
        $data->expects(self::once())->method('closeCursor')
            ->willThrowException(new PDOException('Fixture cursor cleanup failed.'));

        $pdo->method('prepare')->willReturnCallback(
            fn(string $sql): PDOStatement => str_starts_with($sql, 'SELECT COUNT(') ? $this->countStatement() : $data,
        );
        $management = (new PdoEligibilityRuntimeFactory($pdo))->createManagementService();

        try {
            $management->inspectRules(new RuleCriteria(new Subject('product', '150')), new PageRequest());
        } catch (Throwable $failure) {
            if ($readFails) {
                self::assertSame($readFailure, $failure);
            } else {
                self::assertInstanceOf(InvalidPersistedRuleStateException::class, $failure);
                self::assertStringContainsString('subject_type', $failure->getMessage());
            }

            return;
        }

        self::fail('Inspection must fail when row reading or mapping fails.');
    }

    private function countStatement(): PDOStatement
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('bindValue')->willReturn(true);
        $statement->method('execute')->willReturn(true);
        $statement->method('columnCount')->willReturn(1);
        $statement->method('fetch')->willReturn(['count' => 1], false);
        $statement->method('errorCode')->willReturn('00000');

        return $statement;
    }
}
