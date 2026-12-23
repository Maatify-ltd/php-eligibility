# Eligibility Usage Guide

This guide is the consumer-facing entry point for `maatify/php-eligibility`.
It explains what the package provides, which public API surface to choose, what
to send, what to receive, and which responsibilities remain with the Host.

The root [Package Reference](../../ELIGIBILITY_PACKAGE_REFERENCE.md) remains
the canonical public runtime and behavioral contract and contains the complete
Public Runtime API inventory.

## Overview

Eligibility answers one reusable question:

```text
Subject + Context + active Rules -> EligibilityDecision
```

The package is framework-neutral and uses typed PHP values and services. A Host
defines the meaning of Subject types and Context dimensions, wires the package's
PDO adapters, manages the package-owned schema, and maps the typed result to its
own API or UI behavior.

This guide describes the `1.0.0-rc.5` target with Stable Persistence. For
published releases, see the guides at the [RC.4 tag](https://github.com/Maatify-ltd/php-eligibility/blob/v1.0.0-rc.4/docs/guides/USAGE_GUIDE.md),
the [RC.3 tag](https://github.com/Maatify-ltd/php-eligibility/blob/v1.0.0-rc.3/docs/guides/USAGE_GUIDE.md)
and the [RC.2 tag](https://github.com/Maatify-ltd/php-eligibility/blob/v1.0.0-rc.2/docs/guides/USAGE_GUIDE.md).

For local development, install dependencies with Composer before running the
examples:

```bash
composer update --no-interaction --prefer-dist --no-progress
php examples/exception-handling.php
```

The database-backed examples use these environment variables and never contain
credentials:

```text
ELIGIBILITY_DB_HOST
ELIGIBILITY_DB_PORT
ELIGIBILITY_DB_NAME
ELIGIBILITY_DB_USER
ELIGIBILITY_DB_PASSWORD
```

The runnable database examples are fail-closed and accept only a dedicated
local test database: `ELIGIBILITY_DB_HOST` must be exactly `127.0.0.1` or
`localhost`, and `ELIGIBILITY_DB_NAME` must match a clear `*_test` database
name. They reject any other Host or database name before creating PDO or
executing the schema. If a variable is absent or a guard fails, the example
prints `SKIP` and exits without attempting a connection. The examples apply
the package's `schema/eligibility_rules.sql` asset and use the same PDO
connection for every Eligibility adapter and the shared transaction runner.

## Upgrading from Eligibility RC.4

The upgrade needs no change in code, schema, or connection settings. RC.4 and
the `1.0.0-rc.5` target have the same public API and dependency constraints.
After `1.0.0-rc.5` is published, run
`composer require maatify/php-eligibility:1.0.0-rc.5@RC`.

Every operation now works with `PDO::ATTR_CASE` set to `PDO::CASE_UPPER`. With
RC.4, evaluation, the management reads, and
`replaceDimensionRules()` failed on it.

## Upgrading from Eligibility RC.3

Published Eligibility RC.3 pins `maatify/php-persistence 1.0.0-rc.1`.
Eligibility RC.4 and later require Stable Persistence `^1.2`. Prepare for any cached
page migration described below before updating your installed dependencies.

1. If Persistence is only a transitive dependency, remove its explicit RC.1
   entry from your Composer root with
   `composer remove maatify/php-persistence --no-update`. If the application
   directly requires Persistence, set a compatible Stable constraint with
   `composer require 'maatify/php-persistence:^1.2' --no-update`.
2. Resolve Eligibility and its dependencies together with
   `--with-all-dependencies` so Composer can replace the locked RC.1. After
   `1.0.0-rc.5` is published, run
   `composer require maatify/php-eligibility:1.0.0-rc.5@RC --with-all-dependencies`.
   For a checkout, configure the path repository described in
   [Development access](../../README.md#development-access), then run
   `composer require maatify/php-eligibility:dev-local --with-all-dependencies`.
3. Verify that `composer show maatify/php-persistence` reports Stable `1.2.0`
   or a later 1.x version.
4. Check the PDO connection that runs `updateRuleEffect()`, `deactivateRule()`,
   and `reactivateRule()` against
   [Single-Rule command connections](../../ELIGIBILITY_PACKAGE_REFERENCE.md#single-rule-command-connections).
   A connection that worked with RC.3 can now be refused with
   `InvalidTransactionConfigurationException`, for example a persistent
   connection, a `PDO` subclass, or SERIALIZABLE isolation. Create it with
   `Pdo\Mysql::ATTR_MULTI_STATEMENTS => false`, and apply the schema asset on a
   separate connection.
5. When one of these commands raises `RuleConcurrencyConflictException` with
   `connectionDiscardRequired()` true, or `RuleMutationSettlementException`,
   discard the PDO connection. Read the stored Rule on a new connection before
   you decide to retry. Do not run these commands inside a transaction runner
   that sends a rollback on its own, because it would use the discarded
   connection.
6. When any Management operation in a Host transaction raises
   `RuleConcurrencyConflictException` with `transactionRolledBack()` true, the
   database has already undone the whole transaction. Repeat all of its work,
   not only the failed command. Check `connectionDiscardRequired()` first:
   - If it is true, step 5 applies. Send nothing else on that connection, not
     even `rollBack()`, and repeat the work on a new connection.
   - If it is false, the failure did not prove that the connection must be
     discarded, but this is not proof that the connection is usable. If
     `inTransaction()` still returns true, call `rollBack()` before any other
     statement, and discard the connection if that call fails.
7. If you decorate `RuleCommandRepositoryInterface`, for example to audit or
   invalidate a cache, note that `replaceDimensionRules()` no longer calls its
   `updateEffect()`, `deactivate()`, or `reactivate()` methods. Decorate
   `EligibilityManagementServiceInterface` instead.

Keep the published RC.3 dependency constraints if you continue to use that release.

The following changes apply to callers of `inspectRules()` and
`inspectActiveDimensionKeys()` or callers that build the shared page DTO
directly.

- `SortDirectionEnum` now reports `Asc` and `Desc` through `->name`, `cases()`,
  and case reflection. Existing `SortDirectionEnum::ASC` and
  `SortDirectionEnum::DESC` references still resolve. Use the backing value
  (`$page->sortDirection->value`) or the JSON `sort_direction` field for
  persisted or compared direction codes. Both still expose `ASC` and `DESC`.
- If you cache complete pages using PHP's native serialization, invalidate
  and regenerate the entries, or read them while Persistence RC.1 is still
  installed and migrate to a format that stores the backing value. Stable
  Persistence cannot decode the old enum case embedded in those pages.
- If you construct `PageResultDTO` yourself, pass a canonical `sortBy`
  identifier such as `dimension_key`. Stable Persistence rejects a sort
  identifier ending in a line feed. Pages returned by Eligibility use
  canonical identifiers.

## What Eligibility provides

- Typed `Subject`, `Context`, `Rule`, and decision values.
- Exact matching of validated canonical strings without trimming, case folding,
  coercion, transliteration, or Unicode normalization.
- Single and ordered batch evaluation through
  `EligibilityEvaluationServiceInterface`.
- Rule management through `EligibilityManagementServiceInterface`, including
  lifecycle, effect, active-dimension, replacement, and Subject cleanup
  operations.
- Direct-PDO MySQL-compatible persistence adapters with package-owned tables,
  typed semantic failures, and shared transaction/savepoint composition.
- Deterministic ordering for returned collections and input-order preservation
  for `SubjectDecisionCollectionDTO`.

## What Eligibility does NOT provide

- It does not validate that a Host-owned Product, Category, Payment Method,
  Shipping Method, Promotion, or other external Subject exists.
- It does not define the business meaning of dimension keys such as `country`
  or `customer_type`.
- It does not replace intrinsic Host-domain visibility, publication, stock,
  pricing, tenant, or authorization rules.
- It does not provide controllers, HTTP responses, UI messages, translations,
  framework bindings, ORM integration, or a query builder.
- It does not infer behavior between different Subjects or dimensions.
- It targets a Pre-Stable source/release line and does not define a Stable
  release line.

## Host responsibilities

The Host must:

- Convert external identifiers to canonical strings before constructing
  `Subject` or Context values.
- Define stable Subject-type and dimension-key semantics and perform any
  domain-specific validation or normalization before the package boundary.
- Decide which Context dimensions are required for each application flow.
- Create/configure the caller-owned PDO and apply the schema using a trusted
  database configuration, then pass it to `PdoEligibilityRuntimeFactory`.
- Give `updateRuleEffect()`, `deactivateRule()`, and `reactivateRule()` a
  connection that meets the
  [single-Rule command conditions](../../ELIGIBILITY_PACKAGE_REFERENCE.md#single-rule-command-connections).
- Use the factory's two service methods for the default Management and
  Evaluation composition; all components use that same PDO connection.
- Keep the PDO error mode under Host control. A statement failure that PDO
  reports through a return value in `PDO::ERRMODE_SILENT` or
  `PDO::ERRMODE_WARNING` still fails the operation:
  - Statements that Eligibility runs directly raise a `PDOException` that
    carries the driver's `errorInfo` and follows the same typed-conflict
    mapping as a thrown PDO failure.
  - `updateRuleEffect()`, `deactivateRule()`, and `reactivateRule()` raise the
    shared `MatchedMutationExecutionException`, which carries the SQLSTATE and
    driver code when available, with the same typed-conflict mapping. A lost
    connection raises `RuleMutationSettlementException` in every error mode.
  - `inspectRules()` and `inspectActiveDimensionKeys()` raise the shared
    `PaginationExecutionException`.
  - In `replaceDimensionRules()` and `cleanupSubject()`, a failed transaction
    start, commit, savepoint, or savepoint release raises the shared
    `TransactionExecutionException`. When the operation has already failed,
    rollback cleanup is best effort and the original failure propagates
    unchanged.

  These `maatify/php-persistence` exceptions carry no PDO `errorInfo`. See
  the [Package Reference](../../ELIGIBILITY_PACKAGE_REFERENCE.md) for the
  complete failure contract.
- Own the outer transaction when Eligibility mutation is composed with a larger
  Host operation.
- Combine the Eligibility decision with the Host domain's own lifecycle and
  visibility rules.
- Clean up Eligibility records when an external Subject is permanently deleted.

## Capability decision map

Use the smallest public surface that matches the task:

| If you need to… | Start here | Runnable example |
|---|---|---|
| Evaluate one Subject | [Evaluate one Subject](#evaluate-one-subject) | [`basic-evaluation.php`](../../examples/basic-evaluation.php) |
| Evaluate several Subjects in deterministic input order | [Evaluate many Subjects](#evaluate-many-subjects) | [`batch-evaluation.php`](../../examples/batch-evaluation.php) |
| Create a Rule | [Create a Rule](#create-a-rule) | [`management-lifecycle.php`](../../examples/management-lifecycle.php) |
| Read one Rule | [Read one Rule](#read-one-rule) | [`management-lifecycle.php`](../../examples/management-lifecycle.php) |
| Read Rules by criteria | [Read Rules by criteria](#read-rules-by-criteria-paginated) | [`management-lifecycle.php`](../../examples/management-lifecycle.php) |
| Read Rule lifecycle summary | [Read the Rule lifecycle summary](#read-the-rule-lifecycle-summary) | [`management-lifecycle.php`](../../examples/management-lifecycle.php) |
| Find active dimension keys | [Find active dimension keys](#find-active-dimension-keys-paginated) | [`management-lifecycle.php`](../../examples/management-lifecycle.php) |
| Change a Rule effect | [Update a Rule effect](#update-a-rule-effect) | [`management-lifecycle.php`](../../examples/management-lifecycle.php) |
| Deactivate a Rule | [Deactivate a Rule](#deactivate-and-reactivate-a-rule) | [`management-lifecycle.php`](../../examples/management-lifecycle.php) |
| Reactivate a Rule | [Deactivate a Rule](#deactivate-and-reactivate-a-rule) | [`management-lifecycle.php`](../../examples/management-lifecycle.php) |
| Replace one complete dimension atomically | [Replace dimension Rules](#replace-dimension-rules) | [`replace-dimension-rules.php`](../../examples/replace-dimension-rules.php) |
| Remove all Rules for one Subject | [Clean up a Subject](#clean-up-a-subject) | [`management-lifecycle.php`](../../examples/management-lifecycle.php) |
| Construct the default PDO runtime | [Production PDO wiring](#production-pdo-wiring) | [`persistence-wiring.php`](../../examples/persistence-wiring.php) |
| Participate in a Host-owned transaction | [Host-owned transactions](#host-owned-transactions) | [`replace-dimension-rules.php`](../../examples/replace-dimension-rules.php) |
| Handle typed package failures | [Typed exceptions](#typed-exceptions) | [`exception-handling.php`](../../examples/exception-handling.php) |

The intended relationship is:

```text
Guide explanation <-> Runnable example <-> Current public API
```

## Public API usage contract

### Evaluate one Subject

#### Purpose

Evaluate one external Subject against the active Rules loaded for it.

#### Input

- `Subject`: canonical `subjectType` and `subjectId` strings.
- `Context`: zero or more unique `ContextDimension` values.

#### Public call and return type

```php
use Maatify\Eligibility\Evaluation\Service\EligibilityEvaluationServiceInterface;

$decision = $evaluation->decide($subject, $context);
// EligibilityDecision
```

The interface signature is:

```php
decide(Subject $subject, Context $context): EligibilityDecision
```

#### Observable behavior

Only active Rules are evaluated. Rules are grouped by dimension, DENY wins over
matching ALLOW within a dimension, ALLOW Rules form an allow-list, DENY-only
dimensions form a deny-list, and dimensions are combined with AND semantics.
With no active Rules, the result is `EligibilityDecision::unrestricted()`:
eligible with reason code `UNRESTRICTED` and no dimension outcomes.

#### Relevant failures and Host responsibility

Invalid Subject or Context input raises the typed
`InvalidEligibilityInputException`. Persistence failures from the active-rule
reader are not blindly wrapped; unknown external `PDOException`/`Throwable`
values propagate unchanged. The Host still decides whether the Subject is
intrinsically visible or otherwise usable.

#### Runnable example

Run [`examples/basic-evaluation.php`](../../examples/basic-evaluation.php).
It creates an `ALLOW` Rule for `country=EG`, evaluates the same Subject, and
prints the typed decision as JSON.

### Evaluate many Subjects

#### Purpose

Evaluate multiple distinct Subjects against one Context using the bounded bulk
read path.

#### Input, public call, and return type

```php
use Maatify\Eligibility\ValueObject\SubjectCollection;

$decisions = $evaluation->decideMany(
    new SubjectCollection($first, $second),
    $context,
);
// SubjectDecisionCollectionDTO
```

The interface signature is:

```php
decideMany(
    SubjectCollection $subjects,
    Context $context
): SubjectDecisionCollectionDTO
```

#### Observable behavior

The returned `SubjectDecisionCollectionDTO` preserves the accepted input Subject
order. An empty collection is valid and returns an empty result. Duplicate
Subject identities are rejected, and the canonical path uses one bounded bulk
load rather than a query per Subject.

#### Relevant failures and Host responsibility

Duplicate or invalid Subject values raise `InvalidEligibilityInputException`.
The Host chooses the input order and owns any cross-Subject business policy;
Eligibility does not infer a relationship between Subjects.

#### Runnable example

Run [`examples/batch-evaluation.php`](../../examples/batch-evaluation.php).
It supplies the Subjects in reverse creation order and prints the result in
that same accepted order.

## Management API

All management calls below are methods of
`EligibilityManagementServiceInterface`. The service accepts typed commands or
queries and returns typed values. Application code should not bypass it with
direct SQL.

### Create a Rule

- **Purpose:** Add one active Rule for a Subject, dimension key, dimension
  value, and `RuleEffectEnum::ALLOW` or `RuleEffectEnum::DENY` effect.
- **Input:** `CreateRuleCommand(Subject $subject, mixed $dimensionKey,
  mixed $dimensionValue, RuleEffectEnum $effect)`.
- **Public call:** `$management->createRule($command)`.
- **Return type:** `Rule`.
- **Observable behavior:** A newly created Rule is active. Its natural identity
  is Subject + dimension key + dimension value; effect is mutable state, not
  part of identity.
- **Relevant typed failures:** Invalid canonical input raises
  `InvalidEligibilityInputException`; an existing natural identity raises
  `RuleIdentityConflictException` with the original driver exception preserved
  as `previous` where applicable. Unknown storage failures propagate unchanged.
- **Transaction/concurrency:** This single command is not wrapped by the
  service's multi-step transaction runner. If it is composed with Host work,
  the Host owns the PDO transaction boundary.
- **Host responsibility:** Choose stable dimension semantics and ensure the
  external Subject is valid for the Host domain.
- **Runnable example:** [`management-lifecycle.php`](../../examples/management-lifecycle.php).

### Read one Rule

- **Purpose:** Inspect one Rule by its complete natural identity, whether active
  or inactive.
- **Input:** `RuleIdentity`.
- **Public call:** `$management->inspectRule($identity)`.
- **Return type:** `Rule`.
- **Observable behavior:** The returned Rule exposes `subject`,
  `dimensionKey`, `dimensionValue`, `effect`, and `lifecycle`.
- **Relevant typed failures:** Missing identity raises `RuleNotFoundException`.
  Invalid identity input raises `InvalidEligibilityInputException`; unknown
  storage failures propagate unchanged.
- **Transaction/concurrency:** Read-only; no package-owned transaction is
  opened.
- **Host responsibility:** Treat lifecycle as part of the result; inactive
  Rules remain management-visible but are ignored by evaluation.
- **Runnable example:** [`management-lifecycle.php`](../../examples/management-lifecycle.php).

### Read Rules by criteria (paginated)

- **Purpose:** Read a paginated collection for one Subject, optionally
  filtered by dimension key, lifecycle, and effect.
- **Input:** `RuleCriteria(Subject $subject, ?dimensionKey,
  ?RuleLifecycleEnum $lifecycle, ?RuleEffectEnum $effect)` plus a
  `Maatify\PhpPersistence\Pagination\Criteria\PageRequest` (page, per-page, sort).
- **Public call:** `$management->inspectRules($criteria, $pageRequest)`.
- **Return type:** `Maatify\PhpPersistence\Pagination\DTO\PageResultDTO<Rule>`
  (`data`, `page`, `perPage`, `total`, `filtered`, `totalPages`, `hasNext`,
  `hasPrevious`, `sortBy`, `sortDirection`).
- **Observable behavior:** `total` counts every persisted Rule for the Subject
  before the optional `RuleCriteria` filters; `filtered` counts Rules after
  those filters. Results follow the canonical fixed order: `dimension_key`
  ascending, then `dimension_value` ascending. Page/per-page normalization
  (default per-page 20, bounds 1–200) is delegated to `maatify/php-persistence`.
  `PageRequest.sortBy`/`sortDirection` accept only `null` (canonical order) or
  the explicit equivalent `dimension_key` ascending; any other explicit sort
  request raises `InvalidEligibilityInputException` rather than being
  silently ignored.
- **Relevant typed failures:** Invalid criteria or an unsupported explicit sort
  request raises `InvalidEligibilityInputException`; a malformed persisted Rule
  row raises `InvalidPersistedRuleStateException`; unknown storage failures
  propagate unchanged.
- **Transaction/concurrency:** Read-only; no package-owned transaction is
  opened.
- **Host responsibility:** Use the paginated result for management or
  inspection; do not treat it as a replacement for the active bulk evaluation
  reader, and do not build Host-global pagination on top of it.
- **Runnable example:** [`management-lifecycle.php`](../../examples/management-lifecycle.php).

### Find active dimension keys (paginated)

- **Purpose:** Discover which dimensions currently have at least one active
  Rule for one Subject.
- **Input:** `ActiveDimensionKeysCriteria(Subject $subject)` plus a
  `PageRequest`.
- **Public call:** `$management->inspectActiveDimensionKeys($query, $pageRequest)`.
- **Return type:** `PageResultDTO<ActiveDimensionKeyDTO>`.
- **Observable behavior:** Only active Rules contribute keys; returned keys are
  distinct and in canonical ascending bytewise order. `total` and `filtered`
  are always equal for this query, because no optional domain filter exists
  beyond the active-visibility contract itself. Only the canonical ascending
  `dimension_key` sort is supported; any other explicit sort request raises
  `InvalidEligibilityInputException`.
- **Relevant typed failures:** Invalid Subject input or an unsupported explicit
  sort request raises `InvalidEligibilityInputException`; a malformed
  persisted dimension key raises `InvalidPersistedRuleStateException`; unknown
  storage failures propagate unchanged.
- **Transaction/concurrency:** Read-only; no package-owned transaction is
  opened.
- **Host responsibility:** Interpret the keys according to Host-owned business
  definitions.
- **Runnable example:** [`management-lifecycle.php`](../../examples/management-lifecycle.php).

### Read the Rule lifecycle summary

- **Purpose:** Get an aggregate active/inactive Rule count for one Subject,
  optionally scoped to one exact dimension, without loading every Rule into
  PHP.
- **Input:** `RuleLifecycleSummaryCriteria(Subject $subject, ?dimensionKey)`.
- **Public call:** `$management->inspectRuleLifecycleSummary($criteria)`.
- **Return type:** `RuleLifecycleSummaryDTO` (`totalRules`, `activeRules`,
  `inactiveRules`; `totalRules === activeRules + inactiveRules`).
- **Observable behavior:** The aggregate is computed in the database. An empty
  Subject/dimension scope returns exactly `0`/`0`/`0`.
- **Relevant typed failures:** Invalid criteria raises
  `InvalidEligibilityInputException`; unknown storage failures propagate
  unchanged.
- **Transaction/concurrency:** Read-only; no package-owned transaction is
  opened.
- **Host responsibility:** Use this for lightweight operational counts instead
  of paginating through every Rule just to count lifecycle state.
- **Runnable example:** [`management-lifecycle.php`](../../examples/management-lifecycle.php).

### Update a Rule effect

- **Purpose:** Change ALLOW to DENY or DENY to ALLOW without changing the Rule
  identity.
- **Input:** `UpdateRuleEffectCommand(RuleIdentity $identity,
  RuleEffectEnum $effect)`.
- **Public call:** `$management->updateRuleEffect($command)`.
- **Return type:** `void`.
- **Observable behavior:** The natural identity remains unchanged. Updating an
  inactive Rule does not reactivate it. Repeating the same update is safe.
- **Relevant typed failures:** Missing identity raises `RuleNotFoundException`;
  invalid values raise `InvalidEligibilityInputException`. An ineligible
  connection raises `InvalidTransactionConfigurationException` before any write.
  See [Typed exceptions](#typed-exceptions) for conflicts and unconfirmed outcomes.
- **Transaction/concurrency:** Locks the Rule by its identity, then writes. The
  change is committed on an idle connection and stays pending in a Host
  transaction, which the Host owns.
- **Host responsibility:** Re-evaluate or invalidate any Host cache according
  to its own policy after changing a Rule.
- **Runnable example:** [`management-lifecycle.php`](../../examples/management-lifecycle.php).

### Deactivate and reactivate a Rule

- **Purpose:** Change the lifecycle state while preserving the Rule's natural
  identity and management record.
- **Input:** `DeactivateRuleCommand(RuleIdentity)` or
  `ReactivateRuleCommand(RuleIdentity)`.
- **Public call:** `$management->deactivateRule($command)` or
  `$management->reactivateRule($command)`.
- **Return type:** `void`.
- **Observable behavior:** Deactivation makes the Rule invisible to evaluation
  but still visible to management reads. Reactivation makes it eligible for
  evaluation again. Both operations are safe to repeat.
- **Relevant typed failures:** Missing identity raises `RuleNotFoundException`;
  invalid identity raises `InvalidEligibilityInputException`. The connection
  and conflict failures are those of [Update a Rule effect](#update-a-rule-effect).
- **Transaction/concurrency:** The same as
  [Update a Rule effect](#update-a-rule-effect).
- **Host responsibility:** Decide when an inactive record should remain for
  audit or future reuse; Eligibility does not hard-delete on deactivation.
- **Runnable example:** [`management-lifecycle.php`](../../examples/management-lifecycle.php).

### Replace dimension Rules

- **Purpose:** Set the complete desired active Rule set for one Subject and one
  dimension.
- **Input:** `ReplaceDimensionRulesCommand(Subject $subject, mixed
  $dimensionKey, DesiredRuleCollection $desiredRules)`, where each
  `DesiredRule` contains one dimension value and effect.
- **Public call:** `$management->replaceDimensionRules($command)`.
- **Return type:** `void`.
- **Observable behavior:** Existing identities are reused; effects are updated;
  inactive desired identities are reactivated; missing identities are created;
  omitted active identities are deactivated; omitted inactive identities remain
  inactive. Other dimensions and Subjects are untouched. An empty desired
  collection deactivates all active Rules for that dimension without hard
  deletion. Repeating the same desired set is idempotent.
- **Relevant typed failures:** Invalid command or duplicate desired values raise
  `InvalidEligibilityInputException`. At the package-owned PDO
  command/mutation boundary, documented exact driver error number `1062`
  converts to `RuleIdentityConflictException`, while documented exact driver
  error numbers `1205` and `1213` convert to
  `RuleConcurrencyConflictException`. Each typed conversion preserves the
  original `PDOException` as `previous`. Every other unknown or unclassified
  PDO/storage failure propagates unchanged. Generic SQLSTATE values such as
  `HY000` or `40001` alone are not classification evidence, and the boundary
  does not blanket-wrap `PDOException` or `Throwable`.
- **Transaction/concurrency:** `EligibilityManagementService` depends on
  `SavepointTransactionRunnerInterface`; production PDO wiring supplies
  `PdoSavepointTransactionRunner`. The service locks the Subject coordination
  row, reads the complete Subject + dimension state, and applies the replacement
  as one atomic operation. Concurrent replacements cannot expose a partial or
  mixed dimension state. The same-PDO requirement applies to the production PDO
  composition.
- **Host responsibility:** Pass adapters and the transaction runner built from
  the same PDO. If a Host transaction is already active, the Host owns the
  outer commit or rollback; Eligibility uses an operation-local savepoint and
  does not commit or fully roll back the Host transaction.
- **Runnable example:** [`replace-dimension-rules.php`](../../examples/replace-dimension-rules.php).

### Clean up a Subject

- **Purpose:** Remove all package-owned Rules and coordination metadata for one
  Subject.
- **Input:** `CleanupSubjectCommand(Subject $subject)`.
- **Public call:** `$management->cleanupSubject($command)`.
- **Return type:** `void`.
- **Observable behavior:** All Rules for the supplied Subject are physically
  removed, other Subjects are untouched, and cleanup for a Subject with no
  Rules is an idempotent success.
- **Relevant typed failures:** Invalid Subject input raises
  `InvalidEligibilityInputException`; unknown storage failures propagate
  unchanged.
- **Transaction/concurrency:** Uses the same shared transaction runner,
  Subject coordination lock, and Host-owned outer-transaction/savepoint rules
  as replacement.
- **Host responsibility:** Invoke cleanup when the external Subject is
  permanently deleted; the package does not discover Host deletions itself.
- **Runnable example:** The setup in each database-backed example calls
  `cleanupSubject` for its isolated example Subject; the lifecycle flow is
  shown in [`management-lifecycle.php`](../../examples/management-lifecycle.php).

## Important input and output types

These are the types a consumer needs to understand to call the public API.

### Inputs

- **`Subject`** — immutable canonical `subjectType` + `subjectId` identity.
  Host numeric IDs must become strings before construction.
- **`SubjectCollection`** — ordered distinct Subjects for `decideMany()`;
  duplicate identities are rejected and an empty collection is valid.
- **`Context`** — immutable collection of dimensions sorted canonically.
  Duplicate dimension keys are invalid; an entirely empty Context is valid.
- **`ContextDimension`** — one canonical dimension key and a
  `ContextValueCollection`; `ContextDimension::fromStrings()` is the concise
  construction helper.
- **`ContextValue`** — one canonical Context value. A present dimension's
  values are a semantic set; duplicate values are invalid.
- **`CreateRuleCommand`** — Subject, dimension key, dimension value, and
  `RuleEffectEnum` for one new active Rule.
- **`RuleIdentity`** — Subject type, Subject ID, dimension key, and dimension
  value; effect and lifecycle are intentionally not part of identity.
- **`RuleCriteria`** — paginated management read criteria for Subject,
  optional dimension key, optional lifecycle, and optional effect.
- **`ActiveDimensionKeysCriteria`** — Subject query for active dimension keys.
- **`RuleLifecycleSummaryCriteria`** — Subject and optional exact dimension key
  scope for the lifecycle count summary.
- **`Maatify\PhpPersistence\Pagination\Criteria\PageRequest`** — page, per-page, and
  optional sort input shared by both paginated Management reads.
- **`DesiredRule` / `DesiredRuleCollection`** — desired values and effects for
  one replacement; desired values must be unique and are canonically ordered.
- **`ReplaceDimensionRulesCommand`** — Subject, dimension key, and complete
  desired collection for atomic replacement.
- **`CleanupSubjectCommand`** — Subject cleanup request.

### Outputs

- **`EligibilityDecision`** — `eligible`, `reasonCode`, and ordered dimension
  outcomes. `UNRESTRICTED` means eligible with no active Rule dimensions;
  `ELIGIBLE` and `DENIED` include dimension outcomes.
- **`SubjectDecisionDTO`** — one Subject paired with its
  `EligibilityDecision`.
- **`SubjectDecisionCollectionDTO`** — ordered distinct batch results matching the
  supplied Subject order.
- **`Rule`** — Subject, dimension key, dimension value, effect, and lifecycle;
  `naturalIdentity()` returns its `RuleIdentity`.
- **`RuleCollection`** — unique Rules in canonical identity order.
- **`Maatify\PhpPersistence\Pagination\DTO\PageResultDTO<T>`** — one page of paginated
  Management results (`data`, `page`, `perPage`, `total`, `filtered`,
  `totalPages`, `hasNext`, `hasPrevious`, `sortBy`, `sortDirection`); used for
  both `inspectRules()` (`PageResultDTO<Rule>`) and `inspectActiveDimensionKeys()`
  (`PageResultDTO<ActiveDimensionKeyDTO>`).
- **`ActiveDimensionKeyDTO`** — one canonical active dimension key.
- **`RuleLifecycleSummaryDTO`** — `totalRules`/`activeRules`/`inactiveRules`
  count summary; `totalRules === activeRules + inactiveRules`.

The decision trace also contains dimension outcomes and matched Rule references
through the public decision model. Consumers should use the machine-readable
reason codes and values for application behavior and provide translations or
presentation text in the Host.

## Production PDO wiring

The Eligibility persistence implementation uses direct PDO. The recommended production
construction path accepts a Host-created PDO and uses the package factory:

```php
$factory = new PdoEligibilityRuntimeFactory($pdo);
$management = $factory->createManagementService();
$evaluation = $factory->createEvaluationService();
```

`PdoEligibilityRuntimeFactory` does not create/configure PDO, apply schema, or
own credentials. It returns the public service interfaces and preserves the
same-PDO transaction boundary. Direct adapter/service construction remains an
advanced extension path when a consumer genuinely needs explicit composition;
ordinary consumers do not need to know `RuleMutationSupportInterface`.

Apply `schema/eligibility_rules.sql` as an installation asset. It is safe to
reapply with `CREATE TABLE IF NOT EXISTS`, but it is not an automatic migration
runner. Do not put Host credentials in examples or package configuration.

See [`persistence-wiring.php`](../../examples/persistence-wiring.php) for a
runnable construction-only example.

## Host-owned transactions

`replaceDimensionRules()` and `cleanupSubject()` use the shared
`SavepointTransactionRunnerInterface`. In production PDO composition, that
interface is supplied internally by the factory as `PdoSavepointTransactionRunner`. When no outer
transaction is active, the runner owns the complete operation transaction. When
a Host transaction is already active on the same PDO connection, the runner
creates an operation-local savepoint, releases it on success, and rolls back to
it on failure. It never commits or fully rolls back the Host transaction.

A `replaceDimensionRules()` call that owns its transaction runs it under READ
COMMITTED, which avoids gap locks between replacements of unrelated Subjects.
This applies to that transaction only. A session that uses statement-based
binary logging and a Host transaction keep their own isolation level. The
result is the same, but under REPEATABLE READ a concurrent change is more likely
to end in a typed `RuleConcurrencyConflictException`.

The Host must commit or roll back its outer transaction. A failed operation is
propagated; the package does not swallow the original Throwable. The
[`replace-dimension-rules.php`](../../examples/replace-dimension-rules.php)
example starts a Host-owned transaction around a complete replacement and then
commits it explicitly.

## Typed exceptions

Package-defined failures implement
`Maatify\Eligibility\Exception\EligibilityExceptionInterface`:

- `InvalidEligibilityInputException` — canonical input, collection, or bound
  violations.
- `RuleNotFoundException` — a requested Rule identity is absent for inspection
  or a lifecycle/effect mutation.
- `RuleIdentityConflictException` — a create would duplicate a natural Rule
  identity; the original driver exception is preserved where applicable.
- `RuleConcurrencyConflictException` — a documented exact MySQL/MariaDB driver
  error number `1205` or `1213` at the package-owned PDO command/mutation
  boundary. The original failure is preserved as `previous`. When
  `connectionDiscardRequired()` is true, send nothing else on the PDO
  connection, not even `rollBack()`. When `transactionRolledBack()` is true, a
  deadlock undid the whole transaction, and all of its work must be repeated.
  Both can be true after an effect or lifecycle command. This does
  not classify arbitrary concurrency or driver failures; generic SQLSTATE
  values such as `HY000` or `40001` alone are not evidence, and the PDO
  boundary does not blanket-wrap `PDOException` or `Throwable`.
- `RuleMutationSettlementException` — an effect or lifecycle command failed and
  the state of its connection could not be confirmed. The original failure is
  `previous`. Discard the PDO connection and read the stored Rule on a new one.
- `InvalidPersistedRuleStateException` — package-owned malformed persisted
  Eligibility Rule state. It covers Rule hydration corruption (a non-array
  row shape, non-string column keys, a missing or non-string required persisted
  column, an invalid persisted canonical Subject/dimension component, or a
  persisted `effect`/`lifecycle` value not represented by
  `RuleEffectEnum`/`RuleLifecycleEnum`) and lifecycle-summary aggregate
  inconsistency where the independent persisted total differs from active
  plus inactive counts because a persisted lifecycle value is unrecognized.
  It extends the shared `maatify/exceptions` `SystemMaatifyException` (System
  category, HTTP 500, unsafe). On the hydration path, an original
  `InvalidEligibilityInputException` or `ValueError` is preserved as
  `previous` when wrapping occurs; the summary mismatch has no wrapped
  Throwable by itself.

An exact documented driver error number `1062` is classified as
`RuleIdentityConflictException`; exact documented driver error numbers `1205`
and `1213` are classified as `RuleConcurrencyConflictException`. Every other
unknown or unclassified external `PDOException`, PDO/storage failure, or other
`Throwable` propagates unchanged, except when an effect or lifecycle command
must report `RuleMutationSettlementException`.
Consumers may catch the package marker for a package-level boundary, or catch a
specific exception when the application needs different recovery behavior.

See [`exception-handling.php`](../../examples/exception-handling.php) for a
database-free typed validation example.

## Runnable examples

Manual database-backed examples intentionally emit `SKIP:` when their explicit
local `ELIGIBILITY_DB_*` environment is absent or unsafe. The maintained
`composer test:examples` smoke gate provisions the canonical disposable
environment, runs every discovered standalone `examples/*.php` process, and
treats an unexpected `SKIP:` as a failure. It shares the same Compose lifecycle
as Integration and the Consumer Harness.

| Example | Demonstrates |
|---|---|
| [`basic-evaluation.php`](../../examples/basic-evaluation.php) | PDO wiring, one Rule, and one Subject decision. |
| [`batch-evaluation.php`](../../examples/batch-evaluation.php) | Ordered `SubjectCollection` and `decideMany()`. |
| [`management-lifecycle.php`](../../examples/management-lifecycle.php) | Create, inspect, criteria reads, active dimensions, the Rule lifecycle summary, effect, deactivate, reactivate, and Subject cleanup. |
| [`replace-dimension-rules.php`](../../examples/replace-dimension-rules.php) | Atomic complete-dimension replacement and Host-owned transaction participation. |
| [`persistence-wiring.php`](../../examples/persistence-wiring.php) | Caller-owned PDO → `PdoEligibilityRuntimeFactory` → Management / Evaluation service interfaces. |
| [`exception-handling.php`](../../examples/exception-handling.php) | Typed package exception handling without a database. |

Every example declares strict types, requires the production Composer autoload,
uses only the current public package API, and avoids test fixtures, private
helpers, framework assumptions, and real credentials.
