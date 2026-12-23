<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Management\Repository\Pdo;

use Maatify\Eligibility\Common\CanonicalString;
use Maatify\Eligibility\Management\Repository\RuleCommandRepositoryInterface;
use Maatify\Eligibility\Management\Repository\RuleMutationSupportInterface;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\Eligibility\Exception\InvalidPersistedRuleStateException;
use Maatify\Eligibility\Exception\RuleConcurrencyConflictException;
use Maatify\Eligibility\Exception\RuleIdentityConflictException;
use Maatify\Eligibility\Exception\RuleMutationSettlementException;
use Maatify\Eligibility\Management\Command\CleanupSubjectCommand;
use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\Command\DeactivateRuleCommand;
use Maatify\Eligibility\Management\Command\ReactivateRuleCommand;
use Maatify\Eligibility\Management\Command\UpdateRuleEffectCommand;
use Maatify\Eligibility\ValueObject\Rule;
use Maatify\Eligibility\ValueObject\RuleCollection;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\Enum\RuleLifecycleEnum;
use Maatify\Eligibility\Repository\Pdo\PdoRuleHydrationTrait;
use Maatify\PhpPersistence\Transaction\Criteria\SafeMatchedIdentityMutationPlan;
use Maatify\PhpPersistence\Transaction\DTO\MatchedMutationSettlementDTO;
use Maatify\PhpPersistence\Transaction\Enum\MatchedMutationDispositionEnum;
use Maatify\PhpPersistence\Transaction\Exception\InvalidTransactionConfigurationException;
use Maatify\PhpPersistence\Transaction\Exception\MatchedMutationExecutionException;
use Maatify\PhpPersistence\Transaction\Repository\PdoSafeMatchedMutationAttempt;
use Maatify\PhpPersistence\Transaction\ValueObject\MatchedMutationIdentityDomain;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Direct-PDO Rule mutation and Subject-coordination adapter.
 *
 * Natural-identity uniqueness conflicts and unresolved lock-wait-timeout/deadlock
 * conflicts are translated to typed package exceptions while unrelated PDO
 * failures propagate. Effect and lifecycle commands use the shared matched
 * mutation, and report RuleMutationSettlementException when the state of the
 * connection cannot be confirmed. Lock creation is transaction-scoped and is
 * used by the management service for atomic desired-state replacement.
 */
final class PdoRuleCommandRepository implements
    RuleCommandRepositoryInterface,
    RuleMutationSupportInterface
{
    use PdoRuleHydrationTrait;

    private const TABLE = 'maa_eligibility_rules';

    private const SUBJECT_LOCK_TABLE = 'maa_eligibility_subject_locks';

    public function __construct(private readonly PDO $pdo) {}

    /** Persists a new active Rule and translates duplicate natural identity to a typed conflict. */
    public function create(CreateRuleCommand $command): Rule
    {
        $subjectType = CanonicalString::validateSubjectType($command->subject->subjectType);
        $subjectId = CanonicalString::validateSubjectId($command->subject->subjectId);
        $dimensionKey = CanonicalString::validateDimensionKey($command->dimensionKey);
        $dimensionValue = CanonicalString::validateDimensionValue($command->dimensionValue);

        $statement = $this->prepareMutation(
            'INSERT INTO `' . self::TABLE . '` '
            . '(`subject_type`, `subject_id`, `dimension_key`, `dimension_value`, `effect`, `lifecycle`) '
            . 'VALUES (?, ?, ?, ?, ?, ?)',
        );

        try {
            $this->bindAndExecute($statement, [
                $subjectType,
                $subjectId,
                $dimensionKey,
                $dimensionValue,
                $command->effect->value,
                RuleLifecycleEnum::ACTIVE->value,
            ]);
        } catch (PDOException $exception) {
            if (MySqlDuplicateKeyClassifier::isDuplicate($exception)) {
                throw new RuleIdentityConflictException(
                    new RuleIdentity($subjectType, $subjectId, $dimensionKey, $dimensionValue),
                    $exception,
                );
            }

            self::propagateMutationFailure($exception);
        }

        return Rule::active(
            $command->subject,
            $dimensionKey,
            $dimensionValue,
            $command->effect,
        );
    }

    /**
     * Mutates effect state and returns false only when the natural identity is absent.
     *
     * @throws RuleConcurrencyConflictException
     * @throws RuleMutationSettlementException When the connection must be discarded.
     * @throws InvalidTransactionConfigurationException When the connection is not eligible.
     */
    public function updateEffect(UpdateRuleEffectCommand $command): bool
    {
        return $this->mutateMatchedRule($command->identity, ['effect' => $command->effect->value]);
    }

    /**
     * Marks the identity inactive without deleting it; false means the identity is absent.
     *
     * @throws RuleConcurrencyConflictException
     * @throws RuleMutationSettlementException When the connection must be discarded.
     * @throws InvalidTransactionConfigurationException When the connection is not eligible.
     */
    public function deactivate(DeactivateRuleCommand $command): bool
    {
        return $this->mutateMatchedRule($command->identity, ['lifecycle' => RuleLifecycleEnum::INACTIVE->value]);
    }

    /**
     * Marks the identity active without creating a duplicate; false means it is absent.
     *
     * @throws RuleConcurrencyConflictException
     * @throws RuleMutationSettlementException When the connection must be discarded.
     * @throws InvalidTransactionConfigurationException When the connection is not eligible.
     */
    public function reactivate(ReactivateRuleCommand $command): bool
    {
        return $this->mutateMatchedRule($command->identity, ['lifecycle' => RuleLifecycleEnum::ACTIVE->value]);
    }

    /** Writes one Rule whose row lock the caller's replacement transaction holds, so the row exists. */
    public function writeLockedRuleState(RuleIdentity $identity, ?RuleEffectEnum $effect, RuleLifecycleEnum $lifecycle): void
    {
        $identity = $this->boundedIdentity($identity);
        $statement = $this->prepareMutation(
            'UPDATE `' . self::TABLE . '` SET `lifecycle` = ?' . ($effect === null ? '' : ', `effect` = ?') . ' '
            . 'WHERE `subject_type` = ? AND `subject_id` = ? AND `dimension_key` = ? AND `dimension_value` = ?',
        );
        $this->executeMutation($statement, [
            $lifecycle->value,
            ...($effect === null ? [] : [$effect->value]),
            ...array_values($this->identityColumns($identity)),
        ]);
    }

    /** Deletes all persisted Rules for the Subject; transaction ownership remains with the service. */
    public function cleanupSubject(CleanupSubjectCommand $command): void
    {
        $statement = $this->prepareMutation(
            'DELETE FROM `' . self::TABLE . '` WHERE `subject_type` = ? AND `subject_id` = ?',
        );
        $this->executeMutation($statement, [
            CanonicalString::validateSubjectType($command->subject->subjectType),
            CanonicalString::validateSubjectId($command->subject->subjectId),
        ]);
    }

    /** Creates or retains the package-owned Subject coordination row for the caller's transaction. */
    public function lockSubjectForMutation(Subject $subject): void
    {
        $statement = $this->prepareMutation(
            'INSERT INTO `' . self::SUBJECT_LOCK_TABLE . '` '
            . '(`subject_type`, `subject_id`) VALUES (?, ?) '
            . 'ON DUPLICATE KEY UPDATE `id` = `id`',
        );
        $this->executeMutation($statement, [
            CanonicalString::validateSubjectType($subject->subjectType),
            CanonicalString::validateSubjectId($subject->subjectId),
        ]);
    }

    /**
     * Requests READ COMMITTED for the replacement transaction that starts next.
     *
     * Its locking read then takes no gap locks, which would make replacements
     * of unrelated Subjects deadlock. The level is not needed for a correct
     * result, so a Host transaction keeps its own, and so does a session with
     * statement-based binary logging, which MySQL does not combine with it.
     */
    public function prepareReplacementTransaction(): void
    {
        if ($this->pdo->inTransaction()) {
            return;
        }

        // Read by position: PDO::ATTR_CASE can change the column names.
        $variable = array_values($this->fetchMutationRows("SHOW SESSION VARIABLES LIKE 'binlog_format'", [])[0] ?? []);
        $format = $variable[1] ?? null;
        if ($format !== 'STATEMENT') {
            $this->executeMutation($this->prepareMutation('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'), []);
        }
    }

    /**
     * Locks and returns the current Rules of one Subject + dimension.
     *
     * While the read waits for one Rule, another transaction can commit a new
     * Rule that sorts before it. The read therefore repeats until it returns
     * no Rule that the previous read had not already locked. Locked Rules
     * cannot change or disappear, so the last result is one committed state.
     */
    public function lockAllForSubjectDimension(Subject $subject, string $dimensionKey): RuleCollection
    {
        $parameters = [
            CanonicalString::validateSubjectType($subject->subjectType),
            CanonicalString::validateSubjectId($subject->subjectId),
            CanonicalString::validateDimensionKey($dimensionKey),
        ];
        $locked = 0;
        do {
            $previouslyLocked = $locked;
            $rows = $this->fetchMutationRows(
                'SELECT `subject_type`, `subject_id`, `dimension_key`, `dimension_value`, `effect`, `lifecycle` '
                . 'FROM `' . self::TABLE . '` FORCE INDEX (`uq_maa_eligibility_rules_natural_identity`) '
                . 'WHERE `subject_type` = ? AND `subject_id` = ? AND `dimension_key` = ? '
                . 'ORDER BY `dimension_value` FOR UPDATE',
                $parameters,
            );
            $locked = count($rows);
        } while ($locked !== $previouslyLocked);

        return new RuleCollection(...array_map($this->hydrate(...), $rows));
    }

    /** Removes coordination metadata after Subject cleanup has completed successfully. */
    public function deleteSubjectCoordination(Subject $subject): void
    {
        $statement = $this->prepareMutation(
            'DELETE FROM `' . self::SUBJECT_LOCK_TABLE . '` WHERE `subject_type` = ? AND `subject_id` = ?',
        );
        $this->executeMutation($statement, [
            CanonicalString::validateSubjectType($subject->subjectType),
            CanonicalString::validateSubjectId($subject->subjectId),
        ]);
    }

    /** @return array{subject_type: string, subject_id: string, dimension_key: string, dimension_value: string} */
    private function identityColumns(RuleIdentity $identity): array
    {
        return [
            'subject_type' => $identity->subjectType,
            'subject_id' => $identity->subjectId,
            'dimension_key' => $identity->dimensionKey,
            'dimension_value' => $identity->dimensionValue,
        ];
    }

    private function boundedIdentity(RuleIdentity $identity): RuleIdentity
    {
        return new RuleIdentity(
            CanonicalString::validateSubjectType($identity->subjectType),
            CanonicalString::validateSubjectId($identity->subjectId),
            CanonicalString::validateDimensionKey($identity->dimensionKey),
            CanonicalString::validateDimensionValue($identity->dimensionValue),
        );
    }

    /**
     * Delegates one effect or lifecycle UPDATE to the shared matched mutation,
     * which locks the Rule by its complete natural identity before it writes.
     *
     * An idle connection commits the change; an active Host transaction keeps
     * it pending. A connection outside the shared contract is refused before
     * any write by the shared InvalidTransactionConfigurationException.
     *
     * @param non-empty-array<'effect'|'lifecycle', string> $assignments
     */
    private function mutateMatchedRule(RuleIdentity $identity, array $assignments): bool
    {
        $identity = $this->boundedIdentity($identity);
        $columns = $this->identityColumns($identity);
        $plan = new SafeMatchedIdentityMutationPlan(
            $this->currentSchema(),
            self::TABLE,
            array_map(static fn(string $value): MatchedMutationIdentityDomain => MatchedMutationIdentityDomain::binary(), $columns),
            ['effect', 'lifecycle'],
        );
        // Sessions without strict SQL mode stay supported: the stored values
        // are package enums, and any counted diagnostic fails the command.
        $attempt = PdoSafeMatchedMutationAttempt::withGuardedNonStrict();

        try {
            return $attempt->runByIdentity($this->pdo, $plan, $columns, $assignments);
        } catch (Throwable $failure) {
            self::propagateMatchedFailure($failure, $attempt->settlement());
        }
    }

    /**
     * Returns the connection's default database, or an empty name that the
     * shared plan refuses. A connection that is already lost is reported like
     * one that is lost during the command.
     *
     * Another driver may not know DATABASE(). It gets a placeholder that never
     * reaches SQL, because the shared attempt refuses the driver first.
     */
    private function currentSchema(): string
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return 'unsupported_driver';
        }

        try {
            // Read by position: PDO::ATTR_CASE can change the column name.
            $schema = array_values($this->fetchRows('SELECT DATABASE()', [])[0] ?? [])[0] ?? null;
        } catch (PDOException $exception) {
            if (
                !MySqlConcurrencyConflictClassifier::isConcurrencyConflict($exception)
                && MySqlConcurrencyConflictClassifier::isConnectionLost($exception)
            ) {
                throw new RuleMutationSettlementException($exception);
            }

            self::propagateMutationFailure($exception);
        }

        return is_string($schema) ? $schema : '';
    }

    /**
     * Keeps the typed concurrency conflict, and never hides that the shared
     * receipt requires the caller to discard the connection.
     */
    private static function propagateMatchedFailure(Throwable $failure, ?MatchedMutationSettlementDTO $settlement): never
    {
        $discard = $settlement?->disposition === MatchedMutationDispositionEnum::DiscardRequired;
        $driverCode = match (true) {
            $failure instanceof PDOException => MySqlConcurrencyConflictClassifier::driverCode($failure),
            $failure instanceof MatchedMutationExecutionException => $failure->driverCode,
            default => null,
        };
        if (MySqlConcurrencyConflictClassifier::isConcurrencyDriverCode($driverCode)) {
            throw new RuleConcurrencyConflictException(
                previous: $failure,
                connectionDiscardRequired: $discard,
                transactionRolledBack: MySqlConcurrencyConflictClassifier::isDeadlock($driverCode),
            );
        }

        throw $discard ? new RuleMutationSettlementException($failure) : $failure;
    }

    /** Prepares a write without letting driver-reported concurrency failures bypass classification. */
    private function prepareMutation(string $sql): PDOStatement
    {
        try {
            return $this->prepareStatement($sql);
        } catch (PDOException $exception) {
            self::propagateMutationFailure($exception);
        }
    }

    /**
     * Executes a command/mutation statement and translates a proven MySQL/MariaDB
     * lock-wait-timeout or deadlock driver code to the typed concurrency conflict.
     * Every other PDO failure propagates unchanged.
     *
     * @param list<string|int> $parameters
     */
    private function executeMutation(PDOStatement $statement, array $parameters): void
    {
        try {
            $this->bindAndExecute($statement, $parameters);
        } catch (PDOException $exception) {
            self::propagateMutationFailure($exception);
        }
    }

    /** Translates documented concurrency errors and preserves the original cause. */
    private static function propagateMutationFailure(PDOException $exception): never
    {
        if (MySqlConcurrencyConflictClassifier::isConcurrencyConflict($exception)) {
            throw new RuleConcurrencyConflictException(
                previous: $exception,
                transactionRolledBack: MySqlConcurrencyConflictClassifier::isDeadlock(
                    MySqlConcurrencyConflictClassifier::driverCode($exception),
                ),
            );
        }

        throw $exception;
    }

    /**
     * Reads rows inside a mutation with the same conflict classification as a write.
     *
     * @param list<string|int> $parameters
     * @return list<array<string, mixed>>
     */
    private function fetchMutationRows(string $sql, array $parameters): array
    {
        try {
            return $this->fetchRows($sql, $parameters);
        } catch (PDOException $exception) {
            self::propagateMutationFailure($exception);
        }
    }
}
