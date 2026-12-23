<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Support;

use Maatify\Eligibility\Management\Command\CleanupSubjectCommand;
use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\Command\DeactivateRuleCommand;
use Maatify\Eligibility\Management\Command\ReactivateRuleCommand;
use Maatify\Eligibility\Management\Command\UpdateRuleEffectCommand;
use Maatify\Eligibility\Management\Criteria\ActiveDimensionKeysCriteria;
use Maatify\Eligibility\Management\Criteria\RuleCriteria;
use Maatify\Eligibility\Management\Criteria\RuleLifecycleSummaryCriteria;
use Maatify\Eligibility\Management\DTO\ActiveDimensionKeyDTO;
use Maatify\Eligibility\Management\DTO\RuleLifecycleSummaryDTO;
use Maatify\Eligibility\Exception\RuleIdentityConflictException;
use Maatify\Eligibility\Evaluation\Repository\ActiveRuleReaderInterface;
use Maatify\Eligibility\Management\Repository\RuleCommandRepositoryInterface;
use Maatify\Eligibility\Management\Repository\RuleManagementQueryInterface;
use Maatify\Eligibility\Management\Repository\RuleMutationSupportInterface;
use Maatify\Eligibility\ValueObject\Rule;
use Maatify\Eligibility\ValueObject\RuleCollection;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Enum\RuleLifecycleEnum;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\Eligibility\ValueObject\SubjectCollection;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;
use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;

/**
 * Deterministic test double for the shared in-memory persistence state.
 *
 * Paginated reads always return one fixed page containing the complete
 * filtered/ordered result, ignoring the supplied `PageRequest` page/per-page
 * fields entirely. This double intentionally does not implement page
 * normalization, per-page normalization, out-of-range handling, offset
 * calculation, or real total-pages/has-next/has-previous computation; those
 * mechanics are owned by `maatify/php-persistence` and are proven only against
 * the real PDO adapter in Integration evidence.
 */
final class InMemoryRuleRepository implements
    RuleCommandRepositoryInterface,
    RuleMutationSupportInterface,
    RuleManagementQueryInterface,
    ActiveRuleReaderInterface
{
    /** @var array<string, Rule> */
    private array $rules = [];

    public int $bulkReadCount = 0;

    public int $lockCount = 0;

    public function seed(Rule ...$rules): void
    {
        foreach ($rules as $rule) {
            $this->rules[$this->identityKey($rule->naturalIdentity())] = $rule;
        }
    }

    public function create(CreateRuleCommand $command): Rule
    {
        $rule = Rule::active(
            $command->subject,
            $command->dimensionKey,
            $command->dimensionValue,
            $command->effect,
        );
        $key = $this->identityKey($rule->naturalIdentity());

        if (isset($this->rules[$key])) {
            throw new RuleIdentityConflictException($rule->naturalIdentity());
        }

        $this->rules[$key] = $rule;

        return $rule;
    }

    public function findByIdentity(RuleIdentity $identity): ?Rule
    {
        return $this->rules[$this->identityKey($identity)] ?? null;
    }

    /** @param PageRequest $pageRequest Unused: this double always returns one fixed page of the complete result. */
    public function findByCriteria(RuleCriteria $criteria, PageRequest $pageRequest): PageResultDTO
    {
        $total = 0;
        $matching = [];
        foreach ($this->rules as $rule) {
            if (!$this->sameSubject($rule->subject, $criteria->subject)) {
                continue;
            }

            $total++;

            if ($criteria->dimensionKey !== null && $rule->dimensionKey !== $criteria->dimensionKey) {
                continue;
            }
            if ($criteria->lifecycle !== null && $rule->lifecycle !== $criteria->lifecycle) {
                continue;
            }
            if ($criteria->effect !== null && $rule->effect !== $criteria->effect) {
                continue;
            }

            $matching[] = $rule;
        }

        $ordered = (new RuleCollection(...$matching))->items();

        return $this->fixedSinglePageResult($ordered, $total);
    }

    public function findActiveForSubjects(SubjectCollection $subjects): RuleCollection
    {
        $this->bulkReadCount++;
        $rules = [];
        foreach ($this->rules as $rule) {
            if ($rule->lifecycle !== RuleLifecycleEnum::ACTIVE) {
                continue;
            }

            foreach ($subjects as $subject) {
                if ($this->sameSubject($rule->subject, $subject)) {
                    $rules[] = $rule;
                    break;
                }
            }
        }

        return new RuleCollection(...$rules);
    }

    /** @param PageRequest $pageRequest Unused: this double always returns one fixed page of the complete result. */
    public function findActiveDimensionKeys(
        ActiveDimensionKeysCriteria $query,
        PageRequest $pageRequest,
    ): PageResultDTO {
        /** @var array<string, true> $keys */
        $keys = [];
        foreach ($this->rules as $rule) {
            if (
                $rule->lifecycle === RuleLifecycleEnum::ACTIVE
                && $this->sameSubject($rule->subject, $query->subject)
            ) {
                $keys[$rule->dimensionKey] = true;
            }
        }

        $ordered = array_keys($keys);
        usort($ordered, static fn(string $left, string $right): int => strcmp($left, $right));
        $dtos = array_map(
            static fn(string $dimensionKey): ActiveDimensionKeyDTO => new ActiveDimensionKeyDTO($dimensionKey),
            $ordered,
        );

        return $this->fixedSinglePageResult($dtos, count($dtos));
    }

    public function summarizeLifecycle(RuleLifecycleSummaryCriteria $criteria): RuleLifecycleSummaryDTO
    {
        $active = 0;
        $inactive = 0;
        foreach ($this->rules as $rule) {
            if (!$this->sameSubject($rule->subject, $criteria->subject)) {
                continue;
            }
            if ($criteria->dimensionKey !== null && $rule->dimensionKey !== $criteria->dimensionKey) {
                continue;
            }

            if ($rule->lifecycle === RuleLifecycleEnum::ACTIVE) {
                $active++;
            } else {
                $inactive++;
            }
        }

        return new RuleLifecycleSummaryDTO($active + $inactive, $active, $inactive);
    }

    public function updateEffect(UpdateRuleEffectCommand $command): bool
    {
        $key = $this->identityKey($command->identity);
        $rule = $this->rules[$key] ?? null;
        if ($rule === null) {
            return false;
        }

        $this->rules[$key] = $rule->withEffect($command->effect);

        return true;
    }

    public function deactivate(DeactivateRuleCommand $command): bool
    {
        return $this->setLifecycle($command->identity, RuleLifecycleEnum::INACTIVE);
    }

    public function reactivate(ReactivateRuleCommand $command): bool
    {
        return $this->setLifecycle($command->identity, RuleLifecycleEnum::ACTIVE);
    }

    public function cleanupSubject(CleanupSubjectCommand $command): void
    {
        foreach ($this->rules as $key => $rule) {
            if ($this->sameSubject($rule->subject, $command->subject)) {
                unset($this->rules[$key]);
            }
        }
    }

    public function lockSubjectForMutation(Subject $subject): void
    {
        $this->lockCount++;
    }

    public function inHostTransaction(): bool
    {
        return false;
    }

    public function lockAllForSubjectDimension(Subject $subject, string $dimensionKey, bool $inHostTransaction): RuleCollection
    {
        $rules = [];
        foreach ($this->rules as $rule) {
            if (
                $this->sameSubject($rule->subject, $subject)
                && $rule->dimensionKey === $dimensionKey
            ) {
                $rules[] = $rule;
            }
        }

        return new RuleCollection(...$rules);
    }

    public function writeLockedRuleState(RuleIdentity $identity, ?RuleEffectEnum $effect, RuleLifecycleEnum $lifecycle): void
    {
        $key = $this->identityKey($identity);
        $rule = $this->rules[$key] ?? throw new \LogicException('Replacement wrote a Rule that it did not read.');

        $this->rules[$key] = ($effect === null ? $rule : $rule->withEffect($effect))->withLifecycle($lifecycle);
    }

    public function deleteSubjectCoordination(Subject $subject): void {}

    /** @return list<Rule> */
    public function allRules(): array
    {
        return array_values($this->rules);
    }

    /**
     * Wraps a complete, already-filtered-and-ordered list as one fixed page
     * containing everything: page 1 of 1 (or 0 pages when empty), with no
     * page/per-page normalization, no offset arithmetic, and no computed
     * has-next/has-previous — both are always `false` because there is only
     * ever this one page. Deliberately not a pagination engine.
     *
     * @template T of array<array-key, mixed>|object
     * @param list<T> $orderedItems
     * @return PageResultDTO<T>
     */
    private function fixedSinglePageResult(array $orderedItems, int $total): PageResultDTO
    {
        $filtered = count($orderedItems);
        if ($filtered === 0) {
            return new PageResultDTO([], 1, 20, $total, 0, 0, false, false, 'dimension_key', SortDirectionEnum::ASC);
        }

        return new PageResultDTO(
            $orderedItems,
            1,
            $filtered,
            $total,
            $filtered,
            1,
            false,
            false,
            'dimension_key',
            SortDirectionEnum::ASC,
        );
    }

    private function setLifecycle(RuleIdentity $identity, RuleLifecycleEnum $lifecycle): bool
    {
        $key = $this->identityKey($identity);
        $rule = $this->rules[$key] ?? null;
        if ($rule === null) {
            return false;
        }

        $this->rules[$key] = $rule->withLifecycle($lifecycle);

        return true;
    }

    private function sameSubject(Subject $left, Subject $right): bool
    {
        return $left->subjectType === $right->subjectType
            && $left->subjectId === $right->subjectId;
    }

    private function identityKey(RuleIdentity $identity): string
    {
        return $this->stringKey($identity->subjectType)
            . $this->stringKey($identity->subjectId)
            . $this->stringKey($identity->dimensionKey)
            . $this->stringKey($identity->dimensionValue);
    }

    private function stringKey(string $value): string
    {
        return strlen($value) . ':' . $value;
    }
}
