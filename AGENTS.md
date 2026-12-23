# Repository Instructions

Before planning, implementing, or reviewing work in this repository, read:

- `docs/php-engineering-standards/STANDARDS_MANIFEST.md`
- the pinned `std-standards-adoption` file recorded by that manifest;
- the full `std-ai-collaboration-workflow` standard before making execution or Git decisions;
- `docs/decisions/DECISIONS_INDEX.md` and every `ACTIVE` decision that applies to the task.

For ordinary engineering work, apply only the final `Resolved Applicable Standards Set` recorded in the manifest. Do not contact upstream or copy additional standards during an ordinary task. Adoption, upgrade, and manifest-validation work must use the exact upstream commit recorded in the manifest and must fail closed when that pinned input is unavailable.

The root `ELIGIBILITY_PACKAGE_REFERENCE.md` is the canonical public/runtime/behavioral contract and complete Public Runtime API inventory for the release target identified in its Status section. Do not change its business semantics without an explicit, reviewable documentation decision. No additional path-specific `AGENTS.md` files currently apply.
