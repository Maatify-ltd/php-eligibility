# DEC-008 — Stable Persistence adoption

## Decision Metadata

| Field | Value |
|---|---|
| Decision ID | DEC-008 |
| Title | Stable Persistence adoption |
| Status | SUPERSEDED |
| Date | 2026-11-29 |
| Scope / Concern | Shared Pagination and Transaction dependency and RC.3 compatibility |
| Decision Authority / Deciders | Project Owner approved the pre-Stable transition after review of the compatibility findings. See the [recorded transition](https://github.com/Maatify-ltd/php-eligibility/pull/46#issuecomment-7248021027). |
| Canonical Contract / Current Owner | [Package Reference](../../ELIGIBILITY_PACKAGE_REFERENCE.md) and [Composer manifest](../../composer.json) |
| Supersedes | [DEC-006](DEC-006-persistence-rc-trial.md) |
| Superseded By | [DEC-009](DEC-009-shared-matched-mutation.md) |

## Context

Published Eligibility `1.0.0-rc.3` requires exactly
`maatify/php-persistence 1.0.0-rc.1`. Stable Persistence
[`1.0.0`](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0)
is available through Composer as source and dist at
`c6aeab8863aa34a43387d0698c42e50841cfa263`. Its
[published artifact verification](https://github.com/Maatify-ltd/php-persistence/issues/88#issuecomment-7246275845)
confirmed the distributed content.

Eligibility exposes the shared `PageResultDTO` from both paginated management
reads. The [comparison in issue #45](https://github.com/Maatify-ltd/php-eligibility/issues/45)
established that the case names change from `ASC` and `DESC` to `Asc` and
`Desc` in property reads, enum case enumeration, and reflection. Old native
serialized page results cannot be loaded using Stable Persistence. The
aliases, backing values, and JSON representation carry forward. Stable
Persistence also rejects trailing line feeds in sort identifiers when callers
construct shared DTOs directly. Eligibility produces canonical sort identifiers.
Use of the affected enum behavior and native payloads by external Hosts has
not been verified.

## Decision

Require `maatify/php-persistence ^1.0` in the checkout, with minimum stability
kept at `stable` and `prefer-stable` enabled. Continue using the shared
paginator and same-PDO savepoint runner. Eligibility retains canonical text
ordering, domain SQL, Rule natural identity, Subject coordination locks, and
the package's exception mapping. The PHP range in DEC-007 carries forward.

The Project Owner accepted the identified pre-Stable compatibility differences
for the proposed RC.4 integration after finding no equivalent way to preserve
the old enum behavior with the published Stable package and the same public
return type. This decision governs the change prepared for review. Merge,
qualification, tagging, and publication remain separate controls.

## Rationale

Stable Persistence ends the exact RC dependency and removes the extra root
stability opt-in for a checkout consumer. Keeping the existing shared
Pagination and Transaction types preserves the public signatures and avoids
duplicating either mechanism. Composer provides one version for the shared
package in a consumer root. The Stable aliases preserve constant access but
cannot restore the previous case identity or serialized bytes. An Eligibility
wrapper cannot override the enum case names or retain the identity of the
shared final result class.

## Consequences

Published RC.3 and its installation instructions remain bound to Persistence
RC.1. Consumers moving to the Stable-based checkout should remove or update a
conflicting RC.1 root constraint, use backing direction values, and rebuild
or migrate old native-serialized pages while the old dependency can still
read them. Direct DTO construction must use canonical sort keys. The
[Usage Guide](../guides/USAGE_GUIDE.md#upgrading-from-eligibility-rc3)
documents the migration. Eligibility rule evaluation, schema, transaction
ownership, and the documented pagination data and metadata contracts carry
forward.
