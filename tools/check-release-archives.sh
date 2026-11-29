#!/usr/bin/env bash
set -euo pipefail

# Release archive verification for maatify/php-eligibility.
#
#   tools/check-release-archives.sh [commit]
#       Structural check of the Git and Composer archives for one commit
#       (default HEAD).
#
#   tools/check-release-archives.sh --rav <exact-version> <full-commit-sha>
#       Release Artifact Verification (RAV) of that exact commit for that exact
#       SemVer target. Adds the Composer manifest and release-facing presentation
#       checks in tools/release-artifact-policy.php to the structural check.
#
# Both modes build each archive from the commit object, compare every archived
# file with the commit's blob without checkout filters, require identical file
# lists from both producers, and remove their temporary worktree and files.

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

git archive --format=tar "$candidate" > "$scratch/git.tar"
git worktree add --quiet --detach "$scratch/checkout" "$candidate"
composer --working-dir="$scratch/checkout" archive --format=tar --dir="$scratch" --file=composer \
    --no-plugins --no-scripts --no-interaction --quiet

# "<blob> <path>" for every regular tracked file of the commit.
git ls-tree -r -z --full-tree "$candidate" | while IFS= read -r -d '' entry; do
    metadata="${entry%%$'\t'*}"
    path="${entry#*$'\t'}"
    case "$path" in
        *$'\n'* | *' '*)
            echo "unsupported tracked path: $path" >&2
            exit 1
            ;;
    esac
    case "${metadata%% *}" in
        100644 | 100755) printf '%s %s\n' "${metadata##* }" "$path" ;;
    esac
done | LC_ALL=C sort -k2 > "$scratch/tracked"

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
    for excluded in .git .gitignore .gitattributes .agents .github AGENTS.md .php-cs-fixer.dist.php docs/php-engineering-standards consumer-harness docker-compose.integration.yml tests tools vendor composer.lock phpstan.neon phpunit.xml.dist; do
        test ! -e "$archive_root/$excluded" || { echo "$producer archive includes $excluded" >&2; exit 1; }
    done

    (cd "$archive_root" && find . -type f | sed 's#^\./##' | LC_ALL=C sort) > "$scratch/$producer-files"
    if [[ "$producer" == composer ]]; then
        diff -u "$scratch/git-files" "$scratch/composer-files" || {
            echo "composer archive file list differs from the git archive" >&2
            exit 1
        }
    fi
    (cd "$archive_root" && git hash-object --no-filters --stdin-paths < "$scratch/$producer-files") \
        | paste -d ' ' - "$scratch/$producer-files" > "$scratch/$producer-hashes"
    unmatched="$(LC_ALL=C comm -23 <(LC_ALL=C sort "$scratch/$producer-hashes") <(LC_ALL=C sort "$scratch/tracked"))"
    if [[ -n "$unmatched" ]]; then
        printf '%s archive file differs from or is absent in %s:\n%s\n' "$producer" "$candidate" "$unmatched" >&2
        exit 1
    fi
    file_count="$(wc -l < "$scratch/$producer-files" | tr -d ' ')"
    source_count="$(grep -c '^src/' "$scratch/$producer-files" || true)"
    printf '%s archive PASS for %s (%s files, %s runtime files)\n' "$producer" "$candidate" "$file_count" "$source_count"

    if [[ -n "$target" ]]; then
        php tools/release-artifact-policy.php "$target" "$archive_root"
        # Both archived manifests equal the commit blob (checked above), so one
        # strict validation covers the distributed Composer manifest.
        # The extracted archive has no VCS metadata, so the target supplies the
        # root version.
        if [[ "$producer" == git ]]; then
            COMPOSER_ROOT_VERSION="$target" composer validate --strict --no-check-publish --no-check-lock \
                --no-interaction --working-dir="$archive_root" >&2
        fi
        printf '%s archive RAV PASS for target %s at %s\n' "$producer" "$target" "$candidate"
    fi
done

if [[ -n "$target" ]]; then
    printf 'Release Artifact Verification PASS: target %s, commit %s\n' "$target" "$candidate"
fi
