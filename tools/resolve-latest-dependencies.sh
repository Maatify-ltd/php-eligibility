#!/usr/bin/env bash
set -euo pipefail

# Latest-compatible dependency resolution on the actual PHP interpreter.
#
#   tools/resolve-latest-dependencies.sh
#
# composer.json pins config.platform.php to the technical minimum, which would
# hide newer releases that need a later patch or minor. This command resolves
# from a temporary manifest without that pin and installs into vendor/. It
# never changes composer.json, and it writes no composer.lock. It fails when
# the resolved graph still carries a platform override. The lowest-supported
# resolution keeps using the pinned minimum.

unset COMPOSER COMPOSER_NO_AUDIT COMPOSER_PREFER_LOWEST COMPOSER_PREFER_STABLE COMPOSER_MINIMAL_CHANGES \
    COMPOSER_IGNORE_PLATFORM_REQS COMPOSER_IGNORE_PLATFORM_REQ

cd "$(dirname "${BASH_SOURCE[0]}")/.."

[[ "$#" -eq 0 ]] || { echo "Usage: $0" >&2; exit 2; }

manifest='.composer-latest.json'
lock='.composer-latest.lock'
cleanup() {
    rm -f "$manifest" "$lock"
}
trap cleanup EXIT

cp composer.json "$manifest"
COMPOSER="$manifest" composer config --unset platform.php
COMPOSER="$manifest" composer update --no-interaction --prefer-dist --no-progress

php -r '
    $lock = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    if (($lock["platform-overrides"] ?? []) !== []) {
        fwrite(STDERR, "error: the resolved graph uses an emulated platform: " . json_encode($lock["platform-overrides"]) . PHP_EOL);
        exit(1);
    }
    printf("LATEST_RESOLUTION_PHP=%s PLATFORM_OVERRIDES=NONE\n", PHP_VERSION);
    foreach (["packages" => "runtime", "packages-dev" => "dev"] as $section => $scope) {
        foreach ($lock[$section] ?? [] as $package) {
            printf("RESOLVED %s %s %s\n", $scope, $package["name"], $package["version"]);
        }
    }
' "$lock"
