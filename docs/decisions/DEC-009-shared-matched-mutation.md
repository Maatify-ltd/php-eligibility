# DEC-009 — Shared matched mutation for Rule commands

## Decision Metadata

| Field | Value |
|---|---|
| Decision ID | DEC-009 |
| Title | Shared matched mutation for Rule commands |
| Status | ACTIVE |
| Date | 2026-12-23 |
| Scope / Concern | Shared Persistence dependency, pagination and transaction boundary, and the effect and lifecycle commands of one Rule |
| Decision Authority / Deciders | The Project Owner decided on 2026-12-23 to adopt the shared Persistence capability before RC.4, and accepted contract breaks in this package during its release candidates. |
| Canonical Contract / Current Owner | [Package Reference](../../ELIGIBILITY_PACKAGE_REFERENCE.md) and [Composer manifest](../../composer.json) |
| Supersedes | [DEC-008](DEC-008-stable-persistence-adoption.md) |

## Context

`updateRuleEffect()`, `deactivateRule()`, and `reactivateRule()` ran an UPDATE
and, when it changed no row, a separate existence read. Another connection
could create the same Rule between the two statements. The command then
reported success although it had changed nothing: a requested DENY could stay
stored as ALLOW. [Issue #44](https://github.com/Maatify-ltd/php-eligibility/issues/44#issuecomment-7315666367)
records the finding, and a deliberate interleaving on MySQL 8.4 reproduced it
with autocommit and inside a Host transaction under READ COMMITTED.

DEC-008 kept the local path because Persistence `1.0.0` accepted only an
integer key. Persistence `1.1.0` added the matched mutation by complete unique
identity for this case, and `1.2.0` added the variant that also accepts
sessions without strict SQL mode.

## Decision

1. Require `maatify/php-persistence ^1.2` and keep `stable` minimum stability.
   This decision does not set the PHP range, which the Composer manifest owns.
2. Run the three single-Rule commands through
   `PdoSafeMatchedMutationAttempt::runByIdentity()` with the four binary
   identity columns, created by `withGuardedNonStrict()`.
3. Accept the connection conditions of that capability for these commands. An
   ineligible connection is refused before any write by the shared
   `InvalidTransactionConfigurationException`. There is no local fallback.
4. Keep driver errors `1205` and `1213` classified as
   `RuleConcurrencyConflictException`, and expose through
   `connectionDiscardRequired()` when the shared receipt retires the
   connection. Any other failure that retires the connection is reported as
   `RuleMutationSettlementException` with the original failure as `previous`.
5. Keep `replaceDimensionRules()` on domain SQL. Under the Subject coordination
   lock it reads the whole Subject + dimension range with a locking read,
   repeats that read until it returns no additional Rule, and writes the
   desired state in the same transaction. The read does not use an older
   REPEATABLE READ snapshot, which can hide newer Rules. When it owns the
   transaction, it requests READ COMMITTED for that transaction only, which
   avoids gap locks in this read. A Host transaction, and a session with
   statement-based binary logging, keep their isolation level. Under
   REPEATABLE READ the read can take gap locks, so replacements of unrelated
   Subjects can deadlock. A deadlock is reported as in item 4.
   The shared contract also excludes a runner that sends cleanup after a
   retired connection, which is how the replacement transaction works.
6. Carry forward from DEC-008 without change: the shared paginator, the
   same-PDO savepoint runner, the accepted `SortDirectionEnum` and native
   serialization differences, canonical text ordering, domain SQL, Rule
   natural identity, and Subject coordination locks.

## Rationale

The shared capability locks the identity, writes once, and settles the
transaction, so success always describes a Rule that the command matched. A
local repair would repeat a mechanism that the shared package owns. Before the
first Stable release, narrowing the supported connections is acceptable, and
an explicit refusal is safer than a silent false success.

## Consequences

- Hosts need Persistence `1.2.0` or later, and a connection that meets the
  conditions in the Package Reference for the three commands.
- After a deadlock in one of these commands, the Host must open a new
  connection.
- Each command sends additional session checks. In a local measurement, 50
  updates in one transaction took about 1.4 to 1.8 seconds instead of 0.08.
  Bulk changes should use `replaceDimensionRules()`.
- The [Usage Guide](../guides/USAGE_GUIDE.md#upgrading-from-eligibility-rc3)
  documents the migration. Merge, qualification, and publication remain
  separate controls.
