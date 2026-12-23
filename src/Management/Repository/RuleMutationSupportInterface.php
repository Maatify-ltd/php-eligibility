<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Management\Repository;

use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Enum\RuleLifecycleEnum;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\Eligibility\ValueObject\RuleCollection;

/**
 * @internal Eligibility-specific persistence support for atomic mutation flows.
 */
interface RuleMutationSupportInterface
{
    /** Acquires the package-owned Subject coordination lock inside a transaction. */
    public function lockSubjectForMutation(Subject $subject): void;

    /** Reports whether the Host already owns a transaction on this connection. */
    public function inHostTransaction(): bool;

    /**
     * Loads and locks the current committed state of every Rule for one
     * Subject + dimension, without the management read bound. The caller holds
     * the Subject lock.
     *
     * Pass true when the Host opened the transaction, because its snapshot can
     * be older than the Subject lock.
     */
    public function lockAllForSubjectDimension(Subject $subject, string $dimensionKey, bool $inHostTransaction): RuleCollection;

    /**
     * Writes the desired state of a Rule returned by lockAllForSubjectDimension()
     * in the same transaction. A null effect keeps the stored effect.
     */
    public function writeLockedRuleState(RuleIdentity $identity, ?RuleEffectEnum $effect, RuleLifecycleEnum $lifecycle): void;

    /** Removes the package-owned coordination metadata after Subject cleanup. */
    public function deleteSubjectCoordination(Subject $subject): void;
}
