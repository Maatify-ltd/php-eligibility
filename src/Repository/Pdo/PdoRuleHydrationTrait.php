<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Repository\Pdo;

use Maatify\Eligibility\Common\CanonicalString;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Enum\RuleLifecycleEnum;
use Maatify\Eligibility\Exception\InvalidEligibilityInputException;
use Maatify\Eligibility\Exception\InvalidPersistedRuleStateException;
use Maatify\Eligibility\ValueObject\Rule;
use Maatify\Eligibility\ValueObject\Subject;
use PDO;
use PDOException;
use PDOStatement;
use ValueError;

/** @internal Shared direct-PDO execution and Rule hydration. */
trait PdoRuleHydrationTrait
{
    private function prepareStatement(string $sql): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw self::reportedPdoFailure($this->pdo, 'prepare');
        }

        return $statement;
    }

    /** @param list<string|int> $parameters */
    private function bindAndExecute(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $index => $parameter) {
            if (!$statement->bindValue(
                $index + 1,
                $parameter,
                is_int($parameter) ? PDO::PARAM_INT : PDO::PARAM_STR,
            )) {
                throw self::reportedPdoFailure($statement, 'bind');
            }
        }

        if (!$statement->execute()) {
            throw self::reportedPdoFailure($statement, 'execute');
        }
    }

    /** Preserves reported driver evidence when PDO did not throw an exception. */
    private static function reportedPdoFailure(PDO|PDOStatement $handle, string $operation): PDOException
    {
        $failure = new PDOException(sprintf('PDO failed to %s an Eligibility statement.', $operation));
        $failure->errorInfo = $handle->errorInfo();

        return $failure;
    }

    /**
     * @param list<string|int> $parameters
     * @return list<array<string, mixed>>
     */
    private function fetchRows(string $sql, array $parameters): array
    {
        $statement = $this->prepareStatement($sql);
        $this->bindAndExecute($statement, $parameters);

        /** @var array<int, mixed> $rawRows */
        $rawRows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $sqlState = $statement->errorCode();
        if ($sqlState !== null && $sqlState !== '00000') {
            throw self::reportedPdoFailure($statement, 'fetch');
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = [];
        foreach ($rawRows as $rawRow) {
            if (!is_array($rawRow)) {
                throw new InvalidPersistedRuleStateException('Expected an array row from persisted Eligibility storage.');
            }

            $row = [];
            foreach ($rawRow as $column => $value) {
                if (!is_string($column)) {
                    throw new InvalidPersistedRuleStateException('Expected string column names from persisted Eligibility storage.');
                }

                $row[$column] = $value;
            }

            $rows[] = self::lowerCaseColumns($row);
        }

        return $rows;
    }

    /**
     * Restores the column names that the package queries use, because the Host
     * can change their case with PDO::ATTR_CASE.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function lowerCaseColumns(array $row): array
    {
        return array_change_key_case($row, CASE_LOWER);
    }

    /** @param array<string, mixed> $row */
    private function hydrate(array $row): Rule
    {
        $subjectType = $this->validatedColumn(
            $row,
            'subject_type',
            static fn(string $value): string => CanonicalString::validateSubjectType($value),
        );
        $subjectId = $this->validatedColumn(
            $row,
            'subject_id',
            static fn(string $value): string => CanonicalString::validateSubjectId($value),
        );
        $dimensionKey = $this->validatedColumn(
            $row,
            'dimension_key',
            static fn(string $value): string => CanonicalString::validateDimensionKey($value),
        );
        $dimensionValue = $this->validatedColumn(
            $row,
            'dimension_value',
            static fn(string $value): string => CanonicalString::validateDimensionValue($value),
        );
        $effect = $this->validatedColumn(
            $row,
            'effect',
            static fn(string $value): RuleEffectEnum => RuleEffectEnum::from($value),
        );
        $lifecycle = $this->validatedColumn(
            $row,
            'lifecycle',
            static fn(string $value): RuleLifecycleEnum => RuleLifecycleEnum::from($value),
        );

        return new Rule(
            new Subject($subjectType, $subjectId),
            $dimensionKey,
            $dimensionValue,
            $effect,
            $lifecycle,
        );
    }

    /**
     * Reads one required string column and classifies malformed persisted
     * Eligibility Rule state as {@see InvalidPersistedRuleStateException},
     * preserving the original validation failure as `previous`.
     *
     * @template T
     * @param array<string, mixed> $row
     * @param callable(string): T $validator
     * @return T
     */
    private function validatedColumn(array $row, string $column, callable $validator): mixed
    {
        $raw = $this->rowString($row, $column);

        try {
            return $validator($raw);
        } catch (InvalidEligibilityInputException|ValueError $exception) {
            throw new InvalidPersistedRuleStateException(
                sprintf('Persisted column `%s` is invalid for Eligibility Rule state.', $column),
                $exception,
            );
        }
    }

    /** @param array<string, mixed> $row */
    private function rowString(array $row, string $column): string
    {
        if (!array_key_exists($column, $row)) {
            throw new InvalidPersistedRuleStateException(
                sprintf('Missing required persisted column `%s`.', $column),
            );
        }

        $value = $row[$column];
        if (!is_string($value)) {
            throw new InvalidPersistedRuleStateException(
                sprintf('Expected string column `%s` in persisted Eligibility storage.', $column),
            );
        }

        return $value;
    }
}
