# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [1.0.0-rc.5] - 2026-12-23

Published on [Packagist](https://packagist.org/packages/maatify/php-eligibility#v1.0.0-rc.5). [Published artifact verification](https://github.com/Maatify-ltd/php-eligibility/pull/60#issuecomment-8001355303).

### Fixed

- Evaluation, the management reads, and `replaceDimensionRules()` work on a
  connection with `PDO::ATTR_CASE` set to `PDO::CASE_UPPER`. They raised
  `InvalidPersistedRuleStateException` for a missing column although the stored
  Rules were valid.

## [1.0.0-rc.4] - 2026-12-23

Published on [Packagist](https://packagist.org/packages/maatify/php-eligibility#v1.0.0-rc.4). [Published artifact verification](https://github.com/Maatify-ltd/php-eligibility/issues/45#issuecomment-7999013998).

### Changed

- Widen the Composer PHP constraint to `^8.4`. The RC.3 patch minimums
  (8.4.27 and 8.5.12) and the PHP 8.6 exclusion are removed. The project that
  installs the package chooses and updates its PHP release. CI verifies PHP
  8.4, 8.5, and 8.6.
- Require Stable `maatify/php-persistence ^1.2`. Consumers upgrading from RC.3
  must remove or update an explicit root pin to Persistence `1.0.0-rc.1@RC`.
- Shared pagination results report the enum case names `Asc` and `Desc`.
  Alias constants, backing values, and pagination JSON remain compatible.
  Rebuild native-serialized RC.3 page caches or migrate them under Persistence
  RC.1 before upgrading. Directly constructed pagination DTOs now reject sort
  identifiers with a trailing line feed. See the
  [upgrade notes](docs/guides/USAGE_GUIDE.md#upgrading-from-eligibility-rc3).
- **Breaking:** `updateRuleEffect()`, `deactivateRule()`, and `reactivateRule()`
  use the shared matched mutation and accept only the connections described in
  the [Package Reference](ELIGIBILITY_PACKAGE_REFERENCE.md#single-rule-command-connections).
  Other connections, such as persistent ones, `PDO` subclasses, or SERIALIZABLE
  sessions, are refused with `InvalidTransactionConfigurationException` before
  any write. After a deadlock in one of these commands, open a new connection.
- `RuleConcurrencyConflictException::connectionDiscardRequired()` and the new
  `RuleMutationSettlementException` report when the PDO connection must be
  discarded.
- `RuleConcurrencyConflictException::transactionRolledBack()` reports that a
  deadlock undid the whole transaction, including earlier Host work. Check
  `connectionDiscardRequired()` first: when it is true, do not send
  `rollBack()` on that connection.
- `replaceDimensionRules()` runs its own transaction under READ COMMITTED,
  except in a session with statement-based binary logging. A Host transaction
  and the session setting keep their isolation level.
- `replaceDimensionRules()` no longer calls `updateEffect()`, `deactivate()`, or
  `reactivate()` on `RuleCommandRepositoryInterface`. A custom decorator of that
  interface no longer observes replacement updates.
- Adopt the pinned engineering standards revision. Release verification now
  checks the archive, Composer manifest, and release presentation for an exact
  target and commit.
- The `LICENSE` names Maatify Ltd. as the copyright holder and licensor, and
  its title no longer refers to RC1. The license terms are unchanged.
- Composer metadata adds descriptive keywords and the `support.security`
  policy link.

### Fixed

- `replaceDimensionRules()` works on the current committed Rules. Inside a Host
  REPEATABLE READ transaction with an older snapshot, it could combine two
  desired sets, skip a needed change, or report success with no stored Rule.
  It could also combine its result with an effect or lifecycle command that
  was running at the same time, or miss a Rule that another transaction added
  together with a change the replacement did see.
- An effect or lifecycle command no longer reports success without changing the
  Rule when another connection creates the same Rule at the same moment.
- With `PDO::ERRMODE_SILENT` or `PDO::ERRMODE_WARNING`, a statement failure
  that PDO reports without throwing in a statement Eligibility runs directly
  now raises a `PDOException` carrying the driver's `errorInfo` instead of
  reporting success, an empty result, or a missing Rule. The command adapter
  applies the documented typed-conflict mapping to these failures. Paginated
  management reads raise the shared `PaginationExecutionException`, and a
  failed transaction start, commit, savepoint, or savepoint release raises the
  shared `TransactionExecutionException`. The
  [Package Reference](ELIGIBILITY_PACKAGE_REFERENCE.md) lists the outcome per
  component, including best-effort cleanup after an earlier failure. The
  caller keeps control of the error mode and of any outer transaction.

## [1.0.0-rc.3] - 2026-11-15

Published on [Packagist](https://packagist.org/packages/maatify/php-eligibility#v1.0.0-rc.3). [Published artifact verification](https://github.com/Maatify-ltd/php-eligibility/pull/42#issuecomment-6886363943).

### Changed

- Require PHP 8.4.27 or later in the 8.4 series, or PHP 8.5.12 or later in the 8.5 series. This narrows the published RC.2 PHP constraint for RC.3.

- Migrate pagination and savepoint handling to `maatify/php-persistence 1.0.0-rc.1`. Advanced integrations using shared pagination or transaction types must update those imports.
- Adopt the current engineering standards and refresh repository documentation.

## [1.0.0-rc.2] - 2026-09-28

Published on [Packagist](https://packagist.org/packages/maatify/php-eligibility).

### Added

- Paginated Rule Management inspection and active-dimension discovery, plus the Rule lifecycle summary.
- Typed classification of malformed persisted Rule state through `InvalidPersistedRuleStateException`.
- Public `PdoEligibilityRuntimeFactory` for caller-owned PDO construction.
- `llms.txt` AI consumer navigation and maintained external-consumer/concurrency verification capability.

### Changed

- The canonical source topology is now the implemented Evaluation + Management capability split.
- The RC1-to-RC2 pre-Stable FQCN migration is reflected in the current public/runtime contract; the Eligibility business and evaluation semantics are unchanged.
- Default Host wiring uses `PdoEligibilityRuntimeFactory`; direct adapters/services remain an advanced explicit composition path.
- Package Reference, Usage Guide, README, schema documentation, security state, and contributor verification guidance are synchronized for RC2.
- Composer 2.10 policy enforcement and the repository-owned real-MySQL verification lifecycle are documented as current contributor gates.

### Fixed

- Malformed persisted Rule/lifecycle state classification and lifecycle-summary undercount behavior.
- Stale or incomplete current-source verification, presentation, and consumer-navigation contracts.

### Compatibility note

RC1 concrete FQCNs moved to the RC2 canonical source topology. No RC1
compatibility aliases or shims are retained. The structural migration does not
change the package's Eligibility business or evaluation semantics.

## [1.0.0-rc.1] - 2026-09-18

### Added

- Comprehensive consumer Usage Guide and capability decision map, runnable public API examples, and README documentation/presentation alignment.
- B1 package foundation for `maatify/php-eligibility`, including the PHP 8.4 Composer contract, production autoload, development tooling, and proprietary Maatify license metadata.
- Immutable typed Subject, Context, Rule, and Decision model primitives with canonical UTF-8 validation, bytewise ordering, lifecycle/effect separation, and construction-time invariants.
- Focused B1 unit coverage for canonical input validation, Context shape, Rule identity, ordering, Decision states, and the Eligibility exception marker.
- B2 typed public evaluation and management seams, including ordered batch Subjects/Decisions, bounded Rule criteria, lifecycle and replacement commands, active-dimension results, replaceable repository contracts, and application service interfaces.
- Focused B2 contract coverage for duplicate-safe batches, canonical ordering, lifecycle-visible management results, replacement intent validation, scalar boundaries, and shared semantic exception hierarchies.
- B3 Eligibility-owned `maa_eligibility_rules` schema and direct-PDO Rule repository foundation, including exact byte-safe persistence, bounded inputs, natural-identity uniqueness, lifecycle/effect primitives, management reads, active-dimension reads, bounded bulk loading, cleanup, and MySQL Integration coverage.
- D2 database compatibility resolution recorded as capability-based MySQL-compatible database-server semantics through direct PDO; PHP runtime requirements are `ext-pdo` and `ext-pdo_mysql`; `mysql:8.4.11` is documented as a reproducibility fixture only, with no minimum MySQL or MariaDB product version claim.
- B4 concrete evaluator and management services, shared single/batch evaluation semantics, typed lifecycle orchestration, atomic dimension replacement, package/Host transaction participation with operation-local savepoints, Subject coordination locking, and focused real-MySQL runtime/concurrency coverage.
- B5 Golden acceptance closure: the executable 52-scenario evidence map, Unit/Golden/Integration/concurrency suites, real-MySQL Integration and repeatability evidence, the Consumer Verification Harness with two clean external-consumer runs, and whole-table residue verification.
- B6 fail-closed CI and release readiness: the `ci-quality`, `ci-tests`, and `ci-integration` GitHub Actions workflows with stable aggregate gates, the PHP `8.4`/`8.5` matrix, newest and lowest dependency ends, real `mysql:8.4.11` integration with repeatability and Harness runs, immutable full-SHA action pins, least-privilege permissions, and workflows linted with the pinned `actionlint` v1.7.12 release verified against its published SHA-256 checksum (no implicit reliance on a PATH binary in required CI).
- B6 maintained local parity tooling: `tools/php-lint.php`, `tools/check-whitespace.sh`, `tools/lint-workflows.sh`, `tools/assert-gate.sh`, `tools/check-local.sh`, `tools/mysql-ready.php`, and the Composer scripts `check:local` and `lint:php`.
- B6 release-facing governance files per the Presentation Standard: `SECURITY.md` (support state, private reporting, scope), `CONTRIBUTING.md` (identity, boundaries, local verification, PR expectations, security route), and `CODE_OF_CONDUCT.md` (community rules).

### Changed

- B6 package presentation rewritten: the README now distinguishes Packagist registration from the `v1.0.0-rc.1` distribution state, and documents requirements, installation state, the public API surface, runtime behavior, persistence/schema, exceptions, security, and local/CI testing.
- Final capability-first source organization is documented, with separate Command, Management Query, Evaluation Read, and internal Mutation Support persistence responsibilities.
- `maatify/persistence ^1.4` is the explicit runtime transaction dependency, and Eligibility now uses its shared `PdoSavepointTransactionRunner` instead of package-local generic transaction/savepoint mechanics.
- Atomic replacement and Subject cleanup, Host-owned outer transaction participation, and Eligibility-owned Subject coordination locking remain preserved under the shared transaction composition.

### Fixed

- B1 structural and invariant failures now use a typed Eligibility exception backed by the shared Maatify validation hierarchy, `RuleReference` now exposes the canonical direct fields, and the runtime PCRE extension contract is declared.

[Unreleased]: https://github.com/Maatify-ltd/php-eligibility/compare/v1.0.0-rc.5...HEAD
[1.0.0-rc.5]: https://github.com/Maatify-ltd/php-eligibility/releases/tag/v1.0.0-rc.5
[1.0.0-rc.4]: https://github.com/Maatify-ltd/php-eligibility/releases/tag/v1.0.0-rc.4
[1.0.0-rc.3]: https://github.com/Maatify-ltd/php-eligibility/releases/tag/v1.0.0-rc.3
[1.0.0-rc.2]: https://github.com/Maatify-ltd/php-eligibility/releases/tag/v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/Maatify-ltd/php-eligibility/releases/tag/v1.0.0-rc.1
