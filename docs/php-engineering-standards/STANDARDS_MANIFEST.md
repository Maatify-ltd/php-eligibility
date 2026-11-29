# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `88059312fe18b845e345d1b2b6d3042376e93c73`
- **Adoption Date:** `2026-11-29`
- **Latest Applicability Re-evaluation:** `2026-11-29` against the exact Adoption Commit.
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None

## Pinned Adoption Control Set

All files below match the exact Adoption Commit byte for byte.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.0.2`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `5.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

## Pinned Operational Assets Set

| Kind | Upstream Path | Local Path | SHA-256 |
|---|---|---|---|
| `skill` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `ad2ad3fd5b1bddc1a344e7aca596aa6a72b363ada1e6036d00a2af317c9f0f97` |
| `skill` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `e1c629c99fafac300977e75cd68077d23ea4015c837eb25023d4705c33eafc42` |
| `deterministic-helper` | `.agents/helpers/maatify-governance-context.php` | `.agents/helpers/maatify-governance-context.php` | `644d935f3f4d669903334ff8f2160ae4166ec3a7f1296587c89851143f7aa831` |

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `5.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md)

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`
- **Activation:** [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md)

## Resolved Applicable Standards Set

The table records the final Stage 2 set for the two activations at `/`.

| Standard ID | Version | Local path | Resolution provenance |
|---|---|---|---|
| `std-package-building` | `7.0.0` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | `composer-package @ /`. Reusable package with package-owned PDO/MySQL repositories, schema and real database verification. The shared Persistence policy applies to its Pagination and Transaction/Savepoint consumption. |
| `std-composer-package` | `8.0.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | `composer-package @ /`. Standalone reusable Composer package with a root Composer manifest and published distribution. |
| `std-ci-workflow` | `8.0.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | `composer-package @ /`. Artifact-root workflows verify the Composer package, including applicable MySQL and consumer gates. |
| `std-library-presentation` | `7.0.0` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | `composer-package @ /`. Consumer-facing standalone package with a Package Reference, guides, runnable examples and artifact-local `llms.txt`. |
| `std-testing` | `4.0.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | `composer-package @ /`. Public evaluation and management workflows and the direct PDO boundary require package-owned regression, integration and real consumer verification. |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | `composer-package @ /`, `repository-governance @ /`. Durable package documentation and repository governance records in the shared root scope. |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | `composer-package @ /`. Repository-owned, manually maintained PHP in runtime, tests, examples and tooling. |
| `std-php-coding-style` | `1.0.3` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | `composer-package @ /`. Repository-owned, manually maintained PHP within the package scope. |
| `std-public-contract-evolution` | `1.0.0` | [PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md](standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) | `composer-package @ /`, `repository-governance @ /`. Published Eligibility RC packages expose Composer, runtime API, DTO, observable behavior and database contracts to external consumers. |
| `std-ai-collaboration-workflow` | `13.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | `repository-governance @ /`. Repository uses the Maatify Owner/Lead/Executor governance and review workflow. |
| `std-github-phase-stack-workflow` | `5.0.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | `repository-governance @ /`. Repository uses the Maatify Phase Stack and a governed RC.4 umbrella integration branch. |
| `std-decision-governance` | `1.0.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | `repository-governance @ /`. Durable indexed repository decisions govern package contracts and verification. |

## Resolution Summary

**Structural resolution.** The Composer Package Profile resolves ten direct candidate references and the Repository Governance Profile resolves five. Both declare `Extends: None`. Documentation Lifecycle and Public Contract Evolution are shared, giving thirteen unique candidates. All thirteen references and their metadata resolve at the exact Adoption Commit. The three Control Set files, twelve applicable standards and three Operational Assets are pinned to that commit. Required local references between pinned standards close within that set.

**Applicability.** External Provider Verification is excluded because Eligibility owns no provider-specific contract. PDO/MySQL is a repository-controlled database boundary. Host and extractable Base Artifact requirements do not apply to this standalone package. The Persistence conditions apply to the package-owned SQL and verification, including use of the published Stable Major 1 line through `maatify/php-persistence: ^1.0`. [DEC-008](../decisions/DEC-008-stable-persistence-adoption.md) supersedes the RC trial. The published RC.3 establishes the Public Contract Evolution scope even when downstream users are unknown. The reviewed RC.1–RC.3 release history, package reference, source and decisions contain no package deprecation or outstanding retirement commitment that requires a root registry. The prior direct pre-Stable migrations are recorded in the release history and decisions.

**Frozen version checks.** Same-version control and engineering artifacts were compared byte for byte with the completed VALID pins at `d3dd98b8d82c8bcdd65614fe4ed80853bdcdcc73` and `c1dbb2da062a35c45638abf2bcb2ae210140eb5d` and with the applicable historical baselines. The selected profiles, Adoption, Composer, Presentation and Public Contract Evolution match the published Persistence 1.0.0 adoption exactly at the artifact level. Package Building `7.0.0`, CI Workflow `8.0.0` and Testing `4.0.0` are the finalized candidates recorded for the selected snapshot in [central PR #218](https://github.com/Maatify-ltd/php-engineering-standards/pull/218). PHP Coding Style `1.0.3` uses the candidate recorded in [central PR #217](https://github.com/Maatify-ltd/php-engineering-standards/pull/217) from the frozen `1.0.2` baseline. Same-version frozen artifacts matched and candidate versions were checked against their separate frozen predecessors. No mixed-commit inputs, additional standards or exceptions apply.

This upgrade replaces `d3dd98b8d82c8bcdd65614fe4ed80853bdcdcc73`. Implementation and release conformance are tracked in [RC.4 plan #45](https://github.com/Maatify-ltd/php-eligibility/issues/45).
