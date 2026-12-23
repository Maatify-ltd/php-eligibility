<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Exception;

use Maatify\Exceptions\Exception\Conflict\GenericConflictMaatifyException;

/** Signals that a concurrent Rule mutation could not be resolved safely. */
final class RuleConcurrencyConflictException extends GenericConflictMaatifyException implements EligibilityExceptionInterface
{
    /**
     * Creates the package-classified unresolved Rule concurrency failure.
     *
     * The default message may be replaced by the caller, and any supplied
     * underlying cause is preserved as the exception's previous cause.
     */
    public function __construct(
        string $message = 'Eligibility Rule concurrency could not be resolved safely.',
        ?\Throwable $previous = null,
        private readonly bool $connectionDiscardRequired = false,
        private readonly bool $transactionRolledBack = false,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Reports whether the caller must stop using the PDO connection. This
     * happens after a deadlock in a single-Rule effect or lifecycle command.
     *
     * Check it before {@see transactionRolledBack()}. When it is true, send
     * nothing else on that connection, not even rollBack(). False is not proof
     * that the connection is usable: cleanup after a failed replacement or
     * Subject cleanup is best effort, and its own failure is not reported.
     */
    public function connectionDiscardRequired(): bool
    {
        return $this->connectionDiscardRequired;
    }

    /**
     * Reports whether a deadlock made the database roll back the whole
     * transaction, including earlier Host work in it.
     *
     * The Host must repeat all work of that transaction, not only the failed
     * command. When {@see connectionDiscardRequired()} is true, it does so on a
     * new connection. Otherwise PDO can still report the transaction as
     * active, and the Host then calls rollBack() before any other statement,
     * and discards the connection when that call fails. False does not prove
     * that a Host transaction is still intact.
     */
    public function transactionRolledBack(): bool
    {
        return $this->transactionRolledBack;
    }
}
