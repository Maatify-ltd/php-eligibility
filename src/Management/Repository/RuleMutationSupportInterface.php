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

    /** Loads every Rule for one Subject + dimension without the management read bound. */
    public function findAllForSubjectDimension(Subject $subject, string $dimensionKey): RuleCollection;

    /**
     * Writes the desired state of a Rule that was read under the Subject lock
     * in the same transaction. A null effect keeps the stored effect.
     * Returns false only when the Rule no longer exists.
     */
    public function writeLockedRuleState(RuleIdentity $identity, ?RuleEffectEnum $effect, RuleLifecycleEnum $lifecycle): bool;

    /** Removes the package-owned coordination metadata after Subject cleanup. */
    public function deleteSubjectCoordination(Subject $subject): void;
}
