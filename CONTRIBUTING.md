# Contributing Guide

See the [README](README.md#status) for the current published release and its verification.

## Package identity and boundaries

- Package: `maatify/php-eligibility`, repository
  `https://github.com/Maatify-ltd/php-eligibility`.
- This is a standalone, framework-neutral eligibility library for PHP `^8.4`.
  Runtime contracts are the canonical source of truth:
  [`ELIGIBILITY_PACKAGE_REFERENCE.md`](ELIGIBILITY_PACKAGE_REFERENCE.md).
- The package owns `src/` (production API) and the schema asset in `schema/`.
  It never queries, mutates, or introspects the Host application's data model.
- Changes that alter public API shape, runtime behavior, persistence, error
  semantics, or the schema are runtime-contract changes and must be reconciled
  with the Package Reference before they can be accepted.

## Ways to contribute

- Bug reports and design/architecture proposals: open a GitHub issue first.
- Code changes: open a pull request; see expectations below.
- Documentation/presentation improvements: PRs are welcome, but they must not
  change runtime contracts and must stay accurate to the actual state
  of the documented release target.
- Vulnerability reports: use the private route documented in
  [SECURITY.md](SECURITY.md), never a public issue.

## Local verification commands

Prerequisites: PHP `^8.4`, Composer, Docker for the real MySQL fixture.

The repository development and verification workflow requires Composer `2.10.x`.
This is a development-tooling policy only; it is not a package runtime or
consumer install requirement.

```bash
composer --version | grep -Eq '^Composer version 2\.10\.'
```

Resolve the latest-compatible dependencies before the local aggregate gate.
`tools/resolve-latest-dependencies.sh` resolves on the PHP interpreter that runs
it, without the `config.platform.php` minimum and without changing
`composer.json`. CI uses the same command:

```bash
tools/resolve-latest-dependencies.sh
composer check:local                 # local gates + Unit + Golden; no dependency matrix
composer check:local -- --with-integration   # adds fresh Integration + Harness + examples lifecycles
composer test:integration                      # focused Integration lifecycle
composer test:harness                          # focused Consumer Harness lifecycle
composer test:examples                          # focused example smoke lifecycle
```

The latest-compatible local sequence matching the authoritative `ci-quality`
Composer contract is:

```bash
composer --version | grep -Eq '^Composer version 2\.10\.'
composer validate --strict
composer check:composer-policy
tools/resolve-latest-dependencies.sh
composer check-platform-reqs
composer dump-autoload --optimize --strict-psr
composer audit --no-interaction --abandoned=fail
```

The lowest-supported local sequence matching `ci-tests / lowest-deps` and
`ci-integration / lowest-integration` is:

```bash
composer update --prefer-lowest --prefer-stable --no-interaction --prefer-dist --no-progress
composer check-platform-reqs
composer test:unit
composer test:golden
composer analyse
composer test:integration
```

Run the lowest-supported sequence separately because it rewrites `vendor/`.
`composer check:local` requires Composer `2.10.x` and mirrors the local static,
policy, Unit, and Golden gates: strict Composer validation, optimized strict
PSR-4 autoload, platform requirements, PHP syntax lint, PHPStan level max (no
baseline or suppressions), PHP formatting, whitespace, fail-closed Composer audit,
workflow lint, Unit, and Golden. It does not run either dependency-resolution
matrix. With `--with-integration` it additionally runs the real-MySQL
Integration suite twice, the two-run Consumer Verification Harness, and the
standalone-example smoke gate. Each invocation provisions and tears down its
own disposable Compose state.

`composer check:style` runs syntax lint and a non-mutating PHP-CS-Fixer check on
the same package-owned PHP files. The checked-in configuration uses the
`@PER-CS3x0` preset, and `composer format` applies it. CI uses PHP 8.4
for the syntax compatibility check. Run the same command under PHP 8.4 to
reproduce that minimum locally. When running the command on PHP 8.5 or later, the lint
also rejects the PHP 8.5 pipe operator in package source.

## Test and Integration requirements

- Unit and Golden suites must pass without a database.
- The real-MySQL Integration suite (no SQLite or mock substitutes) and the
  Consumer Verification Harness require the Docker fixture above and must pass
  before a PR can be green.
- New behavior that changes evaluation or lifecycle semantics should extend the
  canonical Golden acceptance evidence map rather than introduce isolated examples that
  contradict it.
- Concurrency changes need the real-MySQL concurrency coverage to stay intact
  and deterministic.

## Pull request expectations

- Work on a descriptive branch and open pull requests with a clear title,
  scope, and verification summary.
- Keep PRs focused.
- Merge, tagging, release, and publication require explicit owner approval and
  are governed by the applicable release controls.
- No `composer.lock` is tracked for this library (it is a library, not an
  application); do not add one. Generated, cache, and fixture artifacts such as
  `vendor/` and PHPUnit/PHPStan caches must not be committed.
- Before review, run the local parity commands above and make sure the three
  required CI workflows (`ci-quality`, `ci-tests`, `ci-integration`) are green
  on your head, including their aggregate gates.

## Architecture discussion requirements

- Public API and runtime behavior discussions must reference the Package
  Reference and explain the impact on identity, ordering, lifecycle,
  transaction, concurrency, or error contracts.
- Design changes that reshape the package boundaries (what the package does and
  does not do for the Host) require a documented proposal and the tests that
  prove the new invariants.
- Do not weaken production code to make it mockable, and do not suppress
  PHPStan findings.

## Security reporting route

Report suspected vulnerabilities privately via the
[GitHub Security Advisories](https://github.com/Maatify-ltd/php-eligibility/security/advisories/new)
channel described in [SECURITY.md](SECURITY.md). Do not file them as public
issues.

## Release verification

Run these commands from a Git checkout. The `Composer contract` job of
`ci-quality` runs the first two on every change. The exact-target commands
apply only while a release target is being prepared.

- `tools/check-composer-php-boundaries.sh` checks the PHP constraint using
  Composer.
- `tools/check-release-archives.sh [commit]` builds the Git and Composer
  archives of the commit (default `HEAD`). `tools/release-archive-inventory.php`
  derives the expected distribution inventory from the commit with its own
  exclusion policy, independent of `.gitattributes` and `archive.exclude`, and
  fails closed on paths that must never be distributed, such as environment
  files, private keys, credential files, lock files, and local configuration.
  Each archive must contain exactly that inventory, with every file equal to
  the commit's blob and the same executable bit. The path policy does not
  replace semantic secret review.
- `tools/check-release-archives.sh --rav <exact-version> <full-commit-sha>` is
  the mechanical part of Release Artifact Verification. It adds these checks from
  `tools/release-artifact-policy.php` to the archive check:
  - the Composer manifest, with no committed `version` field and no
    pre-release dependency opt-in;
  - the README target identity and exact install command;
  - install commands and links in the consumer documents, including commands
    continued across lines, global options before the subcommand, and an
    abbreviated `require`. A Composer command for the package whose
    subcommand cannot be determined fails;
  - the undated CHANGELOG target section; and
  - the SECURITY release-candidate wording.

  No unpublished target is selected now, so CI does not run this command or
  the install simulation. The change that prepares the next target adds both to
  the `Composer contract` job for that target and the checked-out commit. The
  command prints the SHA-256 of both archives and one line per `RP-` obligation: `A` is
  the mechanical result, and `B` is the semantic part that the Lead must judge.
  A passing command is not Release Artifact Verification. That passes only when
  the Lead has also completed the semantic review and recorded acceptance for
  the exact target and commit in the ordinary work record.
- `tools/simulate-candidate-install.sh <exact-version> <full-commit-sha>`
  installs the commit's archive as the exact target from a fresh Composer root
  with default stability and isolated Composer home and cache. It requires
  network access to Packagist and proves that every runtime dependency
  resolves to a Stable release. It is not Published Artifact Verification.
- `tools/verify-published-artifact.sh <exact-version> <qualified-commit-sha>
  <qualified-git-archive-sha256>` is Published Artifact Verification. Run it
  after the version is available on Packagist, with the commit and the Git
  archive SHA-256 from the retained release qualification evidence. It installs
  the exact version from Packagist in a fresh, isolated Composer root. It proves
  that Composer installed `dist`, that the tag and the package references point
  to the qualified commit, and that every installed file equals the qualified
  archive. It fails when the dist type or URL, a reference, or the installed
  path is missing or ambiguous. Retain its complete output with the release
  record: it holds the installation settings, the dist and source identity,
  the installed path, and the SHA-256 of every installed file. The temporary
  root is deleted. It needs network access and changes nothing in the
  repository.

The RC.5 [qualification](https://github.com/Maatify-ltd/php-eligibility/pull/60#issuecomment-8001294936)
and [published artifact verification](https://github.com/Maatify-ltd/php-eligibility/pull/60#issuecomment-8001355303)
are recorded for tag `v1.0.0-rc.5` and commit
`ada4c476c3f8a09075be61ee76ea66036c1d14ae`. The RC.4 [qualification](https://github.com/Maatify-ltd/php-eligibility/issues/45#issuecomment-7998926658)
and [published artifact verification](https://github.com/Maatify-ltd/php-eligibility/issues/45#issuecomment-7999013998)
are recorded for tag `v1.0.0-rc.4` and commit
`c37bb8b9731451c66f8cd616bc5c07e5fd6e244e`. The RC.3 records are in
[#42](https://github.com/Maatify-ltd/php-eligibility/pull/42) for tag
`v1.0.0-rc.3`. This repository does not retain a historical archive check for
these releases.
