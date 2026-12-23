#!/usr/bin/env bash
set -euo pipefail

# Published Artifact Verification (PAV) for one published release.
#
#   tools/verify-published-artifact.sh <exact-version> <qualified-commit-sha> <qualified-git-archive-sha256>
#
# Run it after the version is available on Packagist. The SHA and the archive
# hash come from the retained release qualification evidence: the Git archive
# SHA-256 that `tools/check-release-archives.sh --rav` printed for that commit.
#
# Packagist serves the GitHub archive of the release tag, so the Git archive of
# the qualified commit is the expected content. The command requires the exact
# version from a fresh Composer root with an isolated home and cache, then
# proves that Composer installed `dist`, that the tag and every reference point
# to the qualified commit, and that the installed files equal that archive.
# The output holds the evidence to retain: the installation settings, the dist
# and source identity from Composer's metadata, the installed path, and the
# SHA-256 of every installed file. The temporary root is deleted afterwards.
# It needs network access. It is not the Consumer Verification Harness.

unset GIT_DIR GIT_WORK_TREE GIT_COMMON_DIR GIT_INDEX_FILE
unset GIT_OBJECT_DIRECTORY GIT_ALTERNATE_OBJECT_DIRECTORIES GIT_NAMESPACE GIT_REPLACE_REF_BASE
export GIT_NO_REPLACE_OBJECTS=1
while IFS= read -r name; do
    unset "$name"
done < <(compgen -e COMPOSER || true)

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
repository='https://github.com/Maatify-ltd/php-eligibility.git'
package='maatify/php-eligibility'

[[ "$#" -eq 3 ]] || { echo "Usage: $0 <exact-version> <qualified-commit-sha> <qualified-git-archive-sha256>" >&2; exit 2; }
version="$1"
sha="$2"
archive_hash="$3"
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo "PAV requires the full 40-character lowercase commit SHA: $sha" >&2; exit 2; }
[[ "$archive_hash" =~ ^[0-9a-f]{64}$ ]] || { echo "PAV requires the SHA-256 of the qualified Git archive: $archive_hash" >&2; exit 2; }
flag="$(php -r 'require $argv[1]; echo Maatify\Eligibility\Tools\releaseArtifactTarget($argv[2])["stabilityFlag"];' \
    "$root/tools/release-artifact-policy.php" "$version" 2>/dev/null)" || {
    echo "PAV requires an exact SemVer version: $version" >&2
    exit 2
}

scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
export COMPOSER_HOME="$scratch/home" COMPOSER_CACHE_DIR="$scratch/cache"

git -C "$root" cat-file -e "$sha^{commit}" 2>/dev/null || { echo "The qualified commit is not in this repository: $sha" >&2; exit 1; }
git -C "$root" archive --format=tar "$sha" > "$scratch/qualified.tar"
actual_hash="$(php -r 'echo hash_file("sha256", $argv[1]);' "$scratch/qualified.tar")"
[[ "$actual_hash" == "$archive_hash" ]] || { echo "The Git archive of $sha has SHA-256 $actual_hash, not the retained $archive_hash" >&2; exit 1; }
mkdir "$scratch/qualified" "$scratch/consumer"
tar -xf "$scratch/qualified.tar" -C "$scratch/qualified"

tag_sha="$(git ls-remote "$repository" "refs/tags/v$version" "refs/tags/v$version^{}" | sort -k2 | tail -n 1 | cut -f1)"
[[ "$tag_sha" == "$sha" ]] || { echo "Tag v$version points to '${tag_sha:-nothing}' instead of the qualified commit $sha" >&2; exit 1; }

printf '{"name": "maatify/eligibility-pav", "type": "project", "config": {"preferred-install": "dist"}}\n' > "$scratch/consumer/composer.json"
composer --version
php -r 'echo "PHP ", PHP_VERSION, "\n";'
printf 'PAV_QUALIFIED_SHA=%s\nPAV_QUALIFIED_ARCHIVE_SHA256=%s\nPAV_TAG_SHA=%s\n' "$sha" "$actual_hash" "$tag_sha"
printf 'PAV_COMPOSER_JSON=%s\n' "$(cat "$scratch/consumer/composer.json")"
printf 'PAV_REQUIRE=%s --prefer-dist --no-interaction --no-progress --no-plugins --no-scripts\n' "$package:$version$flag"
printf 'PAV_PREFERRED_INSTALL=%s\n' "$(composer --working-dir="$scratch/consumer" config preferred-install)"
printf 'PAV_REPOSITORIES=%s\n' "$(composer --working-dir="$scratch/consumer" config repositories)"
composer --working-dir="$scratch/consumer" require "$package:$version$flag" \
    --prefer-dist --no-interaction --no-progress --no-plugins --no-scripts

php "$root/tools/published-artifact-policy.php" "$scratch/consumer/vendor/composer/installed.json" \
    "$version" "$sha" "$scratch/qualified" "$scratch/consumer/vendor/$package"
printf 'Published Artifact Verification PASS: %s %s at %s\n' "$package" "$version" "$sha"
