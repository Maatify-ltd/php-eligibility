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

    /**
     * Prepares the connection for a package-owned replacement transaction.
     * Call it immediately before the transaction runner. It changes nothing
     * when the Host already owns a transaction.
     */
    public function prepareReplacementTransaction(): void;

    /**
     * Loads and locks one committed state of every Rule for one Subject +
     * dimension, without the management read bound. The caller holds the
     * Subject lock.
     */
    public function lockAllForSubjectDimension(Subject $subject, string $dimensionKey): RuleCollection;

    /**
     * Writes the desired state of a Rule returned by lockAllForSubjectDimension()
     * in the same transaction. A null effect keeps the stored effect.
     */
    public function writeLockedRuleState(RuleIdentity $identity, ?RuleEffectEnum $effect, RuleLifecycleEnum $lifecycle): void;

    /** Removes the package-owned coordination metadata after Subject cleanup. */
    public function deleteSubjectCoordination(Subject $subject): void;
}
