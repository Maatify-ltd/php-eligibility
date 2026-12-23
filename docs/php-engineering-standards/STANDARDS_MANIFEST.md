# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `00b71f00231aaaca820703f40e429093cfebee2c`
- **Adoption Date:** `2026-12-23`
- **Latest Applicability Re-evaluation:** `2026-12-23` against the exact Adoption Commit.
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None

## Pinned Adoption Control Set

All files below match the exact Adoption Commit byte for byte.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.1.0`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `7.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

## Pinned Operational Assets Set

| Kind | Upstream Path | Local Path | SHA-256 |
|---|---|---|---|
| `skill` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `3d6d2fa486bd1a568e219472d66a3cdfa527d38c23731a51cf5177be115a582c` |
| `skill` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `5c14a650bf7babb708faee1206c0f1a57e60f10cefb1b62a370183a0ec6708e7` |
| `deterministic-helper` | `.agents/helpers/maatify-governance-context.php` | `.agents/helpers/maatify-governance-context.php` | `128884b90d195a1e593d1bea92e78f5686e99af55fea0bd4b89dce5731187697` |

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `7.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

## Resolved Applicable Standards Set

The table records the final Stage 2 set for the two activations at `/`.

| Standard ID | Version | Local path | Resolution provenance |
|---|---|---|---|
| `std-package-building` | `7.3.0` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | `composer-package @ /`. Reusable package with package-owned PDO/MySQL repositories, schema and real database verification. The shared Persistence policy applies to its Pagination and Transaction/Savepoint consumption. |
| `std-composer-package` | `11.1.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | `composer-package @ /`. Standalone reusable Composer package with a root Composer manifest and published distribution. |
| `std-ci-workflow` | `10.3.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | `composer-package @ /`. Artifact-root workflows verify the Composer package, including applicable MySQL and consumer gates. |
| `std-library-presentation` | `7.1.0` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | `composer-package @ /`. Consumer-facing standalone package with a Package Reference, guides, runnable examples and artifact-local `llms.txt`. |
| `std-testing` | `5.2.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | `composer-package @ /`. Public evaluation and management workflows and the direct PDO boundary require package-owned regression, integration and real consumer verification. |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | `composer-package @ /`, `repository-governance @ /`. Durable package documentation and repository governance records in the shared root scope. |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | `composer-package @ /`. Repository-owned, manually maintained PHP in runtime, tests, examples and tooling. |
| `std-php-coding-style` | `1.1.0` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | `composer-package @ /`. Repository-owned, manually maintained PHP within the package scope. |
| `std-public-contract-evolution` | `1.2.0` | [PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md](standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) | `composer-package @ /`, `repository-governance @ /`. Published Eligibility RC packages expose Composer, runtime API, DTO, observable behavior and database contracts to external consumers. |
| `std-ai-collaboration-workflow` | `14.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | `repository-governance @ /`. Repository uses the Maatify Owner/Lead/Executor governance and review workflow. |
| `std-github-phase-stack-workflow` | `5.1.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | `repository-governance @ /`. Repository uses the Maatify Phase Stack and a governed RC.4 umbrella integration branch. |
| `std-decision-governance` | `1.1.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | `repository-governance @ /`. Durable indexed repository decisions govern package contracts and verification. |

## Resolution Summary

**Structural resolution.** The Composer Package Profile resolves ten direct candidate references and the Repository Governance Profile resolves five. Both declare `Extends: None`. Documentation Lifecycle and Public Contract Evolution are shared, giving thirteen unique candidates. All thirteen references and their metadata resolve at the exact Adoption Commit. The three Control Set files, twelve applicable standards and three Operational Assets are pinned to that commit. Required local references between pinned standards close within that set.

**Applicability.** External Provider Verification §1 excludes this root because Eligibility owns no provider-specific contract: PDO/MySQL is a repository-controlled database boundary. Host, Base Module and Independent Base requirements do not apply to this standalone package. The Persistence conditions apply to the package-owned SQL and verification, including use of the published Stable Major 1 line through `maatify/php-persistence: ^1.0` under [DEC-008](../decisions/DEC-008-stable-persistence-adoption.md). The published release candidates establish the Public Contract Evolution scope even when downstream users are unknown.

**Version integrity.** Each pinned file was compared by Git blob with every same-version copy at the upstream commits recorded by the organization's current adoptions, and no version was found with different content. No mixed-commit inputs, additional standards or exceptions apply.

This record states the completed adoption only. It does not claim that the implementation already conforms to the changed standards. Implementation and release conformance are tracked in [RC.4 plan #45](https://github.com/Maatify-ltd/php-eligibility/issues/45).
