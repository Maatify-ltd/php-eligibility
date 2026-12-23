<div align="center">

# Maatify Eligibility

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://www.maatify.dev/company-profile/maatify_logo_white.svg">
  <source media="(prefers-color-scheme: light)" srcset="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
  <img alt="Maatify.dev" src="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
</picture>

**Package status:**<br>
[![Release state](https://img.shields.io/badge/Status-Release%20Candidate-orange)](#status)
[![Version](https://img.shields.io/badge/Target-1.0.0--rc.5-orange)](#status)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-8892BF)](composer.json)
[![License](https://img.shields.io/badge/License-proprietary-lightgrey)](LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%20max-success)](https://github.com/Maatify-ltd/php-eligibility/actions/workflows/ci-quality.yml)

**Registry and usage:**<br>
[![Packagist](https://img.shields.io/badge/Packagist-package-blue)](https://packagist.org/packages/maatify/php-eligibility)
[![Monthly Downloads](https://img.shields.io/packagist/dm/maatify/php-eligibility?label=Monthly%20Downloads)](https://packagist.org/packages/maatify/php-eligibility)
[![Total Downloads](https://img.shields.io/packagist/dt/maatify/php-eligibility?label=Total%20Downloads)](https://packagist.org/packages/maatify/php-eligibility)
[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)

**Documentation:**<br>
[![Changelog](https://img.shields.io/badge/Changelog-View-blue)](CHANGELOG.md)
[![Package Reference](https://img.shields.io/badge/Package%20Reference-Read-blue)](ELIGIBILITY_PACKAGE_REFERENCE.md)
[![Usage Guide](https://img.shields.io/badge/Usage%20Guide-Read-blue)](docs/guides/USAGE_GUIDE.md)
[![Examples](https://img.shields.io/badge/Examples-Run-blue)](examples/)
[![Schema](https://img.shields.io/badge/Schema-Read-blue)](schema/README.md)
[![Security Policy](https://img.shields.io/badge/Security-Policy-blue)](SECURITY.md)
[![Contributing Guide](https://img.shields.io/badge/Contributing-Guide-blue)](CONTRIBUTING.md)

Framework-neutral eligibility rules and typed decisions that answer one
reusable business question about an external Subject in a supplied Context.

</div>

---

## Package Summary

`maatify/php-eligibility` is a standalone, framework-neutral PHP library that
answers **"Is a given Subject eligible in the supplied Context?"** for domains
such as products, categories, payment methods, shipping, and promotions, so
those domains do not each re-invent a customer/country restriction subsystem.

```text
Host Input -> Public API -> Domain Service -> Integration Boundary -> Observable Result
```

The package knows external identities only. It does not know the database
model, lifecycle, or implementation of the domains that own those identities.

The [Package Reference](ELIGIBILITY_PACKAGE_REFERENCE.md) documents the
`1.0.0-rc.5` target. See the [RC.4 tag](https://github.com/Maatify-ltd/php-eligibility/tree/v1.0.0-rc.4)
for the documentation shipped with the published RC.4 release.

## Status

- **Release artifact target:** `1.0.0-rc.5` (Release Candidate).
- **Publication state at qualification:** `1.0.0-rc.5` unpublished.
- **Published RC at qualification:** [`v1.0.0-rc.4` on Packagist](https://packagist.org/packages/maatify/php-eligibility#v1.0.0-rc.4) ([published artifact verification](https://github.com/Maatify-ltd/php-eligibility/issues/45#issuecomment-7999013998)).
- **Published Stable at qualification:** None.
- **Persistence:** The target requires Stable `maatify/php-persistence ^1.2`.

## Key Features

- Immutable, typed `Subject`, `Context`, `Rule`, and `EligibilityDecision`
  values with canonical UTF-8 string validation and bytewise canonical order.
- Deterministic rule evaluation: ALLOW/DENY effects, active/inactive lifecycle,
  DENY precedence, ALLOW-list and DENY-only semantics, AND across dimensions,
  and no inferred cross-dimension or cross-Subject behavior.
- Fully typed decision output: `EligibilityDecision`, per-dimension
  `DimensionOutcome`, complete `RuleReference` traces, and stable machine
  reason codes.
- Single and ordered batch evaluation with duplicate-Subject rejection, empty
  batch support, and a bounded bulk load path (no canonical N+1 query pattern).
- Management lifecycle: create, paginated inspect/list (including inactive
  Rules, with optional dimension/lifecycle/effect filters), paginated
  active-dimension introspection, a Rule lifecycle count summary, effect and
  lifecycle mutations, atomic `replaceDimensionRules()`, and idempotent
  Subject cleanup.
- Direct-PDO MySQL-compatible persistence with separate command, management
  query, and evaluation-read adapters, plus shared Persistence transaction,
  savepoint, and pagination mechanics and Eligibility-owned coordination
  locking; no Host foreign keys or joins.
- Typed package exceptions on the shared `maatify/exceptions` hierarchy,
  including classification of malformed persisted Rule state, with unknown
  external throwables propagated unchanged unless a Rule command must report
  that its connection has to be discarded.

## Requirements

These requirements describe the `1.0.0-rc.5` target. See [Installation](#installation)
for earlier releases.

| Requirement | Constraint |
|---|---|
| PHP (Composer range) | `^8.4` |
| PHP (verified minors) | PHP 8.4, 8.5, and 8.6, each on a Stable release in CI |
| PHP extensions | `ext-pdo`, `ext-pdo_mysql`, `ext-pcre` |
| Runtime packages | `maatify/exceptions` (`^1.0`), `maatify/php-persistence` (`^1.2`) |
| Database | MySQL-compatible database-server semantics through direct PDO (capability-based; no minimum product version is declared — see [Persistence and Schema](#persistence-and-schema)) |

Eligibility uses the shared `SavepointTransactionRunnerInterface` and
`PdoSavepointTransactionRunner` for transaction ownership, operation-local
savepoints, cleanup, and preservation of the original `Throwable`.
The `1.0.0-rc.5` target and Eligibility `1.0.0-rc.4` use Stable Persistence
`^1.2`; `1.0.0-rc.3` uses Persistence `1.0.0-rc.1`.

The database contract requires transactional InnoDB-style package-owned table
behavior, binary-safe exact-value storage/comparison, the bounded indexed-key
capacity of this package's schema, and the uniqueness/index semantics the
schema uses. Being labelled MySQL-compatible is not enough; the server must
provide those capabilities. MariaDB compatibility is not claimed without
executed MariaDB verification.

## Installation

After `1.0.0-rc.5` is published, install the exact target from Packagist.
Until then the command does not resolve. The root project keeps Composer's
default minimum stability, and Persistence resolves to a Stable `1.x` release
without an extra root requirement.

```bash
composer require maatify/php-eligibility:1.0.0-rc.5@RC
```

Projects on RC.3 must remove or update the explicit root pin to Persistence
`1.0.0-rc.1@RC` first; see the
[upgrade notes](docs/guides/USAGE_GUIDE.md#upgrading-from-eligibility-rc3).
For earlier releases, use the guides at the
[RC.4 tag](https://github.com/Maatify-ltd/php-eligibility/tree/v1.0.0-rc.4), the
[RC.3 tag](https://github.com/Maatify-ltd/php-eligibility/tree/v1.0.0-rc.3) and the
[RC.2 tag](https://github.com/Maatify-ltd/php-eligibility/tree/v1.0.0-rc.2).

### Development access

For development access, use a local checkout through a Composer path repository.
Choose a revision that requires Stable Persistence. If your project already
uses Eligibility RC.3, follow the
[upgrade notes](docs/guides/USAGE_GUIDE.md#upgrading-from-eligibility-rc3)
before resolving the checkout.

```bash
git clone https://github.com/Maatify-ltd/php-eligibility.git .tools/php-eligibility
# Check out the development revision you want to test.
composer config repositories.php-eligibility '{"type":"path","url":".tools/php-eligibility","options":{"symlink":true,"versions":{"maatify/php-eligibility":"dev-local"}}}'
composer require maatify/php-eligibility:dev-local --with-all-dependencies
composer show maatify/php-persistence
```

The `dev-local` identity comes from the path repository configuration. For developing the library itself (running the full local parity suite),
clone into a working directory and follow [Development and Testing](#development-and-testing).

Installation (both paths) requires `ext-pdo`, `ext-pdo_mysql`, and
`ext-pcre`. The package performs no automatic setup: the schema asset is an
install asset ([`schema/eligibility_rules.sql`](schema/eligibility_rules.sql)),
not a migration run at install time.

## Quick Usage

### Evaluation

```php
use Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Evaluation\ValueObject\Context;
use Maatify\Eligibility\Evaluation\ValueObject\ContextDimension;
use Maatify\Eligibility\ValueObject\Subject;

$connect = static fn(bool $multiStatements): PDO => new PDO('mysql:host=127.0.0.1;dbname=app;charset=utf8mb4', 'app', 'secret', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    Pdo\Mysql::ATTR_MULTI_STATEMENTS => $multiStatements,
]);
// Only the schema setup needs multi-statements. Keep them off at runtime.
$connect(true)->exec(file_get_contents(__DIR__ . '/vendor/maatify/php-eligibility/schema/eligibility_rules.sql'));
$pdo = $connect(false);

$factory = new PdoEligibilityRuntimeFactory($pdo);
$management = $factory->createManagementService();
$evaluation = $factory->createEvaluationService();

$subject = new Subject('product', '150');
$management->createRule(new \Maatify\Eligibility\Management\Command\CreateRuleCommand(
    $subject,
    'country',
    'EG',
    RuleEffectEnum::ALLOW,
));
$management->createRule(new \Maatify\Eligibility\Management\Command\CreateRuleCommand(
    $subject,
    'customer_type',
    'blocked',
    RuleEffectEnum::DENY,
));

$decision = $evaluation->decide($subject, new Context(
    ContextDimension::fromStrings('country', 'EG'),
    ContextDimension::fromStrings('customer_type', 'retail'),
));

if ($decision->eligible) {
    // $decision->reasonCode is DecisionReasonEnum::ELIGIBLE
}
```

See the [Usage Guide](docs/guides/USAGE_GUIDE.md) for batch evaluation and
management, including pagination and atomic rule replacement.

## Public Runtime API

Public surface (see the
[Package Reference](ELIGIBILITY_PACKAGE_REFERENCE.md) for the full contract):

- **Values:** `Subject`, `SubjectCollection`, `Context`, `ContextDimension`,
  `ContextValue`, `ContextValueCollection`, `Rule`, `RuleIdentity`,
  `RuleCollection`, `RuleEffectEnum`, `RuleLifecycleEnum`,
  `CanonicalString`.
- **Decisions:** `EligibilityDecision`, `DimensionOutcome`,
  `DimensionOutcomeCollection`, `RuleReference`, `RuleReferenceCollection`,
  `DecisionReasonEnum` (`UNRESTRICTED`, `ELIGIBLE`, `DENIED`),
  `DimensionReasonEnum`.
- **Evaluation service:** `EligibilityEvaluationService` /
  `EligibilityEvaluationServiceInterface` — `decide()` and `decideMany()`.
- **Management service:** `EligibilityManagementService` /
  `EligibilityManagementServiceInterface` — `createRule()`, `inspectRule()`,
  `inspectRules()` (paginated), `inspectActiveDimensionKeys()` (paginated),
  `inspectRuleLifecycleSummary()`, `updateRuleEffect()`, `deactivateRule()`,
  `reactivateRule()`, `replaceDimensionRules()`, `cleanupSubject()`.
- **Persistence contracts:** `RuleCommandRepositoryInterface` owns command
  mutations, `RuleManagementQueryInterface` owns paginated management reads
  and the lifecycle summary aggregate, and `ActiveRuleReaderInterface` owns
  active bulk reads for evaluation. The internal `RuleMutationSupportInterface`
  owns only the coordination lock, complete Subject + dimension mutation read,
  and coordination cleanup needed by atomic replacement/cleanup. Generic
  transaction/savepoint and pagination mechanics are owned by
  `maatify/php-persistence` (`SavepointTransactionRunnerInterface`, `PageRequest`,
  `PageResultDTO`, `PdoPaginator`); Eligibility owns only its domain
  filter/count SQL and row mapping.
- **Default PDO construction:** `PdoEligibilityRuntimeFactory` accepts one
  caller-owned `PDO` and returns the Evaluation and Management service
  interfaces. It creates all default adapters and the savepoint runner over
  that same PDO; it does not create connections, apply schema, own credentials,
  or expose the internal mutation-support contract.
- **PDO adapters:** `PdoRuleCommandRepository`, `PdoRuleManagementQuery`,
  `PdoActiveRuleReader`, and `PdoSavepointTransactionRunner` remain available
  for advanced explicit composition. The command adapter
  implements the Eligibility command and mutation-support contracts; ordinary
  consumers should use the factory.
- **Commands / queries / results:** `CreateRuleCommand`,
  `UpdateRuleEffectCommand`, `DeactivateRuleCommand`, `ReactivateRuleCommand`,
  `DesiredRule`, `DesiredRuleCollection`, `ReplaceDimensionRulesCommand`,
  `CleanupSubjectCommand`, `RuleCriteria` (subject/dimension/lifecycle/effect
  filters), `ActiveDimensionKeysCriteria`, `ActiveDimensionKeyDTO`,
  `RuleLifecycleSummaryCriteria`, `RuleLifecycleSummaryDTO`,
  `SubjectDecisionDTO`, `SubjectDecisionCollectionDTO`.
- **Exceptions:** `EligibilityExceptionInterface`, `InvalidEligibilityInputException`,
  `RuleNotFoundException`, `RuleIdentityConflictException`,
  `RuleConcurrencyConflictException`, `RuleMutationSettlementException`,
  `InvalidPersistedRuleStateException`
  (backed by the shared `maatify/exceptions` hierarchy). Unknown/external
  storage failures (for example an unclassified `PDOException`) propagate
  unchanged, except when an effect or lifecycle command must report
  `RuleMutationSettlementException`.

## Host responsibilities

Apply the schema before creating the runtime. The Host owns access control,
tenant isolation, PDO configuration, and any outer transaction. See the
[Package Reference](ELIGIBILITY_PACKAGE_REFERENCE.md) for rule evaluation,
transaction participation, and the typed errors returned by the package.
The effect and lifecycle commands refuse some connections, such as persistent
ones, `PDO` subclasses, and SERIALIZABLE sessions. See the
[connection conditions](ELIGIBILITY_PACKAGE_REFERENCE.md#single-rule-command-connections).

## Documentation

The [Usage Guide](docs/guides/USAGE_GUIDE.md) contains the capability decision
map and helps a consumer choose the smallest suitable public API surface before
installing or trying the package.

| Document | Purpose |
|---|---|
| [Package Reference](ELIGIBILITY_PACKAGE_REFERENCE.md) | Canonical package contract: identity, Context, Rule, Decision, lifecycle, ordering, pagination, lifecycle summary, persistence, transaction, concurrency, error, batch, and 60-scenario coverage. |
| [Usage Guide](docs/guides/USAGE_GUIDE.md) | Consumer-facing API guide, capability decision map, input/output types, transaction notes, and links to runnable examples. |
| [Runnable Examples](examples/) | Standalone public-API examples for evaluation, batch evaluation, management, replacement, PDO wiring, and typed exception handling. |
| [Schema](schema/README.md) | Persistence contract, tables, bounds, applying/reapplying, and the local MySQL fixture. |
| [CHANGELOG](CHANGELOG.md) | The `1.0.0-rc.5` target, published releases, and compatibility changes. |
| [Security Policy](SECURITY.md) | Support state, vulnerability reporting, and scope. |
| [Contributing Guide](CONTRIBUTING.md) | Contribution expectations, local verification, and PR requirements. |
| [Code of Conduct](CODE_OF_CONDUCT.md) | Community rules and reporting. |

## Persistence and Schema

The package owns two tables with the `maa_eligibility_` prefix:

- `maa_eligibility_rules` — Rules with the exact-string-safe `VARBINARY`
  columns and a 574-byte natural-identity unique key.
- `maa_eligibility_subject_locks` — package-owned coordination rows used by
  replacement and cleanup to serialize per-Subject mutations.

See [schema/README.md](schema/README.md) for bounds, storage guarantees,
transaction/savepoint behavior, and the local `mysql:8.4.11` reproducibility
fixture. The fixture version is **not** a minimum supported product version.

The default runtime composition keeps command, management-query,
evaluation-read, and internal mutation-support responsibilities explicit inside
`PdoEligibilityRuntimeFactory`. The Host creates/configures the PDO, applies
the schema, and may own an outer transaction; the factory builds both service
graphs over that exact PDO. Direct adapter/service construction remains an
advanced extension path. Generic transaction/savepoint mechanics belong to
`maatify/php-persistence`; per-Subject coordination locking remains
Eligibility-owned.

## Quality Status

- PHPStan **level max**, zero errors, no baseline and no suppressions.
- Unit, Golden (60 canonical acceptance scenarios with an executable evidence
  map), real-MySQL Integration, and concurrency/invariant suites.
- Real-service Integration is run on every verified PHP minor with a repeated
  run for cleanup/repeatability evidence; there is no SQLite or mock substitute.
- Consumer Verification Harness: two clean external-consumer runs using
  production autoload, public contracts, and the real persistence boundary.
- Fail-closed CI with stable aggregate gates: `ci-quality`, `ci-tests`,
  `ci-integration`.

## Development and Testing

Prerequisites: PHP `^8.4`, Composer, Docker (for the real MySQL fixture).

The repository development and verification workflow requires Composer `2.10.x`;
this is a tooling policy only and is not a runtime or consumer install
requirement. Verify it before resolving dependencies:

```bash
composer --version | grep -Eq '^Composer version 2\.10\.'
```

Resolve the latest-compatible dependencies and run the local aggregate gate:

```bash
tools/resolve-latest-dependencies.sh
tools/check-local.sh                     # Docker-free local gates, Unit, and Golden
tools/check-local.sh --with-integration  # adds fresh Integration, Harness, and examples lifecycles
composer test:integration                # focused fresh real-MySQL Integration lifecycle
composer test:harness                     # focused fresh Consumer Harness lifecycle
composer test:examples                     # focused fresh standalone-example smoke lifecycle
```

The maintained verification commands require Composer `2.10.x`, a working
Docker daemon with `docker compose`, PHP `^8.4`, and `pdo_mysql`. Each real
service command provisions and tears down its own disposable Compose project
with a dynamic loopback-only MySQL port; manual service startup is not needed.

CI records the actual Stable PHP release with `php
tools/check-php-interpreter.php` on PHP 8.4, 8.5, and 8.6. The [contributing
guide](CONTRIBUTING.md) documents the latest-compatible and lowest-supported
dependency runs.

## License

Use requires a separate written license from Maatify Ltd. See [LICENSE](LICENSE).

## Author

Engineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>
Backend Lead & Technical Architect<br>
[https://www.maatify.dev](https://www.maatify.dev)

---

<div align="center">

[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)

</div>
