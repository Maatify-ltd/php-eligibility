#!/usr/bin/env bash
set -euo pipefail

# Release archive verification for maatify/php-eligibility.
#
#   tools/check-release-archives.sh [commit]
#       Structural check of the Git and Composer archives for one commit
#       (default HEAD).
#
#   tools/check-release-archives.sh --rav <exact-version> <full-commit-sha>
#       Mechanical part of Release Artifact Verification (RAV) of that exact
#       commit for that exact SemVer target. Adds the Composer manifest and release-facing presentation
#       checks in tools/release-artifact-policy.php to the structural check.
#
# Both modes derive the expected distribution inventory from the commit with
# tools/release-archive-inventory.php, independently of .gitattributes and
# archive.exclude, and fail closed on paths that must never be distributed.
# Each producer's archive must contain exactly that inventory, with every file
# equal to the commit's blob without checkout filters and the same executable
# bit. Both modes remove their temporary worktree and files.

unset GIT_DIR GIT_WORK_TREE GIT_COMMON_DIR GIT_INDEX_FILE
unset GIT_OBJECT_DIRECTORY GIT_ALTERNATE_OBJECT_DIRECTORIES GIT_NAMESPACE GIT_REPLACE_REF_BASE
export GIT_NO_REPLACE_OBJECTS=1

cd "$(dirname "${BASH_SOURCE[0]}")/.."

usage() {
    echo "Usage: $0 [commit]" >&2
    echo "       $0 --rav <exact-version> <full-commit-sha>" >&2
    exit 2
}

target=''
if [[ "${1:-}" == '--rav' ]]; then
    [[ "$#" -eq 3 ]] || usage
    target="$2"
    requested="$3"
    php -r 'require $argv[1]; Maatify\Eligibility\Tools\releaseArtifactTarget($argv[2]);' \
        tools/release-artifact-policy.php "$target" 2>/dev/null || {
        echo "RAV target must be an exact SemVer version: $target" >&2
        exit 2
    }
    [[ "$requested" =~ ^[0-9a-f]{40}$ ]] || {
        echo "RAV requires the full 40-character lowercase commit SHA: $requested" >&2
        exit 2
    }
    candidate="$(git rev-parse --verify --quiet "$requested^{commit}" || true)"
    [[ "$candidate" == "$requested" ]] || {
        echo "RAV commit $requested is not a commit object in this repository" >&2
        exit 1
    }
else
    if [[ "$#" -gt 1 || "${1:-}" == -* ]]; then
        usage
    fi
    candidate="$(git rev-parse --verify "${1:-HEAD}^{commit}")"
fi

scratch="$(mktemp -d)"
cleanup() {
    if [[ -e "$scratch/checkout/.git" ]]; then
        git worktree remove --force "$scratch/checkout"
    fi
    rm -rf "$scratch"
}
trap cleanup EXIT

git ls-tree -r -z --full-tree "$candidate" | php tools/release-archive-inventory.php > "$scratch/inventory"
cut -d ' ' -f 3- "$scratch/inventory" > "$scratch/expected-files"
cut -d ' ' -f 2- "$scratch/inventory" > "$scratch/expected-hashes"

git archive --format=tar "$candidate" > "$scratch/git.tar"
git worktree add --quiet --detach "$scratch/checkout" "$candidate"
composer --working-dir="$scratch/checkout" archive --format=tar --dir="$scratch" --file=composer \
    --no-plugins --no-scripts --no-interaction --quiet

for producer in git composer; do
    archive_root="$scratch/$producer"
    mkdir "$archive_root"
    tar -xf "$scratch/$producer.tar" -C "$archive_root"

    if [[ -n "$(find "$archive_root" -type l -print -quit)" ]]; then
        echo "$producer archive contains a symbolic link" >&2
        exit 1
    fi
    for required in LICENSE README.md CHANGELOG.md SECURITY.md CONTRIBUTING.md CODE_OF_CONDUCT.md composer.json \
        ELIGIBILITY_PACKAGE_REFERENCE.md docs/guides/USAGE_GUIDE.md llms.txt schema/eligibility_rules.sql schema/README.md; do
        test -f "$archive_root/$required" || { echo "$producer archive missing $required" >&2; exit 1; }
    done
    for required_directory in src examples; do
        [[ -n "$(find "$archive_root/$required_directory" -type f -name '*.php' -print -quit 2>/dev/null)" ]] || {
            echo "$producer archive missing PHP files under $required_directory/" >&2
            exit 1
        }
    done
    (cd "$archive_root" && find . -type f | sed 's#^\./##' | LC_ALL=C sort) > "$scratch/$producer-files"
    (cd "$archive_root" && git hash-object --no-filters --stdin-paths < "$scratch/$producer-files") \
        | paste -d ' ' - "$scratch/$producer-files" > "$scratch/$producer-hashes"
    # Every archived file that the inventory expects must equal its blob.
    changed="$(LC_ALL=C join -1 2 -2 2 -o 1.2,1.1,2.1 "$scratch/expected-hashes" "$scratch/$producer-hashes" \
        | awk '$2 != $3 { print $1 }')"
    if [[ -n "$changed" ]]; then
        printf '%s archive file differs from the blob in %s: %s\n' "$producer" "$candidate" $changed >&2
        exit 1
    fi
    matched="$(LC_ALL=C join -1 2 -2 2 "$scratch/expected-hashes" "$scratch/$producer-hashes" | wc -l | tr -d ' ')"
    printf '%s archive: %s archived files equal their blobs in %s\n' "$producer" "$matched" "$candidate"
    missing="$(LC_ALL=C comm -23 "$scratch/expected-files" "$scratch/$producer-files")"
    unexpected="$(LC_ALL=C comm -13 "$scratch/expected-files" "$scratch/$producer-files")"
    if [[ -n "$missing$unexpected" ]]; then
        echo "$producer archive file set differs from the commit's distribution inventory:" >&2
        [[ -z "$missing" ]] || printf "missing from $producer archive: %s\n" $missing >&2
        [[ -z "$unexpected" ]] || printf "unexpected in $producer archive: %s\n" $unexpected >&2
        exit 1
    fi
    while read -r mode _ path; do
        if [[ "$mode" == 100755 ]]; then
            test -x "$archive_root/$path" || { echo "$producer archive lost the executable bit of $path" >&2; exit 1; }
        else
            test ! -x "$archive_root/$path" || { echo "$producer archive marks $path executable" >&2; exit 1; }
        fi
    done < "$scratch/inventory"
    file_count="$(wc -l < "$scratch/$producer-files" | tr -d ' ')"
    source_count="$(grep -c '^src/' "$scratch/$producer-files" || true)"
    printf '%s archive PASS for %s (%s files, %s runtime files)\n' "$producer" "$candidate" "$file_count" "$source_count"

    if [[ -n "$target" ]]; then
        php tools/release-artifact-policy.php "$target" "$archive_root"
        # Both archived manifests equal the commit blob (checked above), so one
        # strict validation covers the distributed Composer manifest.
        # The extracted archive has no VCS metadata. COMPOSER_ROOT_VERSION gives
        # Composer the target for this validation only; the committed manifest
        # must not carry a version field (release-artifact-policy.php).
        if [[ "$producer" == git ]]; then
            COMPOSER_ROOT_VERSION="$target" composer validate --strict --no-check-publish --no-check-lock \
                --no-interaction --working-dir="$archive_root" >&2
        fi
        printf '%s archive mechanical RAV checks PASS for target %s at %s\n' "$producer" "$target" "$candidate"
    fi
done

if [[ -n "$target" ]]; then
    for producer in git composer; do
        printf '%s archive SHA-256 %s\n' "$producer" "$(php -r 'echo hash_file("sha256", $argv[1]);' "$scratch/$producer.tar")"
    done
    # Reached only when every mechanical check above passed. The obligations and
    # their A (mechanical) and B (semantic) components are owned by
    # std-library-presentation section 20.2 and std-ci-workflow section 2.5.1.
    for obligation in RP-MANIFEST RP-FILES RP-DIST RP-CL-STRUCT; do
        printf '%s A=PASS\n' "$obligation"
    done
    for obligation in RP-ID-TARGET RP-INSTALL RP-SEC-LIFECYCLE; do
        printf '%s A=PASS B=LEAD-REVIEW-REQUIRED\n' "$obligation"
    done
    for obligation in RP-NO-FALSE-PUB RP-TIME-SCOPE RP-CL-SEMANTIC; do
        printf '%s B=LEAD-REVIEW-REQUIRED\n' "$obligation"
    done
    printf 'Release artifact mechanical checks PASS: target %s, commit %s\n' "$target" "$candidate"
    printf 'Release Artifact Verification is not complete: Lead semantic review and recorded acceptance are required.\n'
fi
