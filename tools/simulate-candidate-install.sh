#!/usr/bin/env bash
set -euo pipefail

# Pre-publication Composer install simulation for one exact release target.
#
#   tools/simulate-candidate-install.sh <exact-version> <full-commit-sha>
#
# Presents the Git archive of the commit as <exact-version> through a path
# repository, then requires "maatify/php-eligibility:<exact-version>" with the
# target's stability flag from a fresh consumer root that keeps Composer's
# default minimum stability. Composer home and cache are isolated. Packagist
# resolves the remaining dependencies, so the command needs network access.
#
# It proves the exact target resolves without any other root opt-in, every
# runtime dependency resolves to a Stable release, platform requirements hold,
# production autoload works, and the installed package equals the archive.
# It is not Published Artifact Verification: no registry metadata is involved.

unset GIT_DIR GIT_WORK_TREE GIT_COMMON_DIR GIT_INDEX_FILE
unset GIT_OBJECT_DIRECTORY GIT_ALTERNATE_OBJECT_DIRECTORIES GIT_NAMESPACE GIT_REPLACE_REF_BASE
export GIT_NO_REPLACE_OBJECTS=1
unset COMPOSER COMPOSER_AUTH COMPOSER_BIN_DIR COMPOSER_VENDOR_DIR COMPOSER_ROOT_VERSION COMPOSER_PREFER_LOWEST \
    COMPOSER_PREFER_STABLE COMPOSER_MIRROR_PATH_REPOS COMPOSER_NO_DEV COMPOSER_DISABLE_NETWORK COMPOSER_IGNORE_PLATFORM_REQS \
    COMPOSER_IGNORE_PLATFORM_REQ COMPOSER_PREFER_DIST COMPOSER_PREFER_SOURCE COMPOSER_MINIMAL_CHANGES

cd "$(dirname "${BASH_SOURCE[0]}")/.."

[[ "$#" -eq 2 ]] || { echo "Usage: $0 <exact-version> <full-commit-sha>" >&2; exit 2; }
target="$1"
requested="$2"
flag="$(php -r 'require $argv[1]; echo Maatify\Eligibility\Tools\releaseArtifactTarget($argv[2])["stabilityFlag"];' \
    tools/release-artifact-policy.php "$target" 2>/dev/null)" || {
    echo "Target must be an exact SemVer version: $target" >&2
    exit 2
}
[[ "$requested" =~ ^[0-9a-f]{40}$ ]] || { echo "A full 40-character lowercase commit SHA is required: $requested" >&2; exit 2; }
[[ "$(git rev-parse --verify --quiet "$requested^{commit}" || true)" == "$requested" ]] || {
    echo "$requested is not a commit object in this repository" >&2
    exit 1
}

scratch="$(mktemp -d)"
trap 'rm -rf "$scratch"' EXIT
mkdir "$scratch/package" "$scratch/consumer"
git archive --format=tar "$requested" | tar -xf - -C "$scratch/package"

export COMPOSER_HOME="$scratch/composer-home"
export COMPOSER_CACHE_DIR="$scratch/composer-cache"
export COMPOSER_NO_INTERACTION=1

cat > "$scratch/consumer/composer.json" <<JSON
{
    "name": "maatify/eligibility-install-simulation",
    "type": "project",
    "repositories": [
        {
            "type": "path",
            "url": "../package",
            "options": {"symlink": false, "versions": {"maatify/php-eligibility": "$target"}}
        }
    ]
}
JSON

cd "$scratch/consumer"
composer --version
php -r 'echo "PHP ", PHP_VERSION, PHP_EOL;'
printf 'Simulating: composer require maatify/php-eligibility:%s%s (commit %s)\n' "$target" "$flag" "$requested"
composer require "maatify/php-eligibility:$target$flag" --no-progress --prefer-dist
composer check-platform-reqs --no-dev

php -d error_reporting=-1 -r '
$root = json_decode((string) file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR);
$target = $argv[1];
$failures = [];
if (array_key_exists("minimum-stability", $root) || array_key_exists("prefer-stable", $root)) {
    $failures[] = "the consumer root must keep the default stability settings";
}
if (array_keys($root["require"] ?? []) !== ["maatify/php-eligibility"]) {
    $failures[] = "the consumer root must require only maatify/php-eligibility";
}
$installed = json_decode((string) file_get_contents("vendor/composer/installed.json"), true, 512, JSON_THROW_ON_ERROR);
foreach ($installed["packages"] as $package) {
    printf("Resolved %s %s (%s)\n", $package["name"], $package["version"], $package["installation-source"] ?? "unknown");
    if ($package["name"] === "maatify/php-eligibility") {
        $package["version"] === $target || $failures[] = "maatify/php-eligibility resolved to " . $package["version"];
    } elseif (preg_match("/\\Av?[0-9]+\\.[0-9]+\\.[0-9]+(?:\\.[0-9]+)?\\z/", $package["version"]) !== 1) {
        $failures[] = $package["name"] . " resolved to non-Stable " . $package["version"];
    }
}
require "vendor/autoload.php";
class_exists(Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory::class)
    || $failures[] = "production autoload cannot load PdoEligibilityRuntimeFactory";
foreach ($failures as $failure) {
    fwrite(STDERR, "Install simulation failure: $failure\n");
}
exit($failures === [] ? 0 : 1);
' "$target"

diff -r "$scratch/package" vendor/maatify/php-eligibility
printf 'Install simulation PASS: target %s, commit %s\n' "$target" "$requested"
