<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tools;

/*
 * Expected distribution inventory for one commit.
 *
 * Reads `git ls-tree -r -z --full-tree <commit>` on standard input and writes
 * "<mode> <blob> <path>" for every tracked file that the package distributes.
 * The repository-owned exclusion policy below is independent of
 * `.gitattributes` and `archive.exclude`, so an archive that drops a
 * distributable file through either mechanism no longer matches the inventory.
 * Paths that must never be distributed fail closed instead of being excluded.
 * A path-based policy does not replace semantic secret review.
 */

/** Development-only paths that the package distribution legitimately omits. */
const RELEASE_ARCHIVE_EXCLUDED_DIRECTORIES = [
    '.agents',
    '.github',
    'consumer-harness',
    'docs/php-engineering-standards',
    'tests',
    'tools',
];

const RELEASE_ARCHIVE_EXCLUDED_FILES = [
    '.gitattributes',
    '.gitignore',
    '.php-cs-fixer.dist.php',
    'AGENTS.md',
    'docker-compose.integration.yml',
    'phpstan.neon',
    'phpunit.xml.dist',
];

/**
 * @return list<string> Reasons a tracked or archived path must never be distributed.
 */
function releaseArchiveProhibitedPathReasons(string $path): array
{
    $segments = explode('/', $path);
    $name = strtolower((string) end($segments));
    $reasons = [];
    foreach ($segments as $segment) {
        if (in_array(strtolower($segment), ['.git', 'vendor', '.idea', '.vscode', '.phpunit.cache'], true)) {
            $reasons[] = 'dependency, VCS, IDE, or cache directory';
        }
    }

    if ($name === '.env' || str_starts_with($name, '.env.')) {
        $reasons[] = 'environment file';
    }

    if (preg_match('/\.(?:pem|key|p12|pfx|jks|keystore|ppk|asc|gpg)\z/', $name) === 1
        || in_array($name, ['id_rsa', 'id_dsa', 'id_ecdsa', 'id_ed25519'], true)) {
        $reasons[] = 'private key or keystore';
    }

    if (in_array($name, ['auth.json', '.netrc', '.npmrc', '.pypirc', '.htpasswd', 'credentials', 'credentials.json'], true)) {
        $reasons[] = 'credential file';
    }

    if (in_array($name, ['composer.lock', 'phpunit.xml', '.php-cs-fixer.php', '.phpunit.result.cache', '.php-cs-fixer.cache', '.ds_store', 'thumbs.db'], true)
        || preg_match('/(?:\A|\.)local(?:\.[^.\/]+)?\z/', $name) === 1) {
        $reasons[] = 'lock, local configuration, cache, or machine file';
    }

    return array_values(array_unique($reasons));
}

/** Reports whether a tracked path belongs to the development-only paths the distribution omits. */
function releaseArchiveIsExcluded(string $path): bool
{
    if (in_array($path, RELEASE_ARCHIVE_EXCLUDED_FILES, true)) {
        return true;
    }

    foreach (RELEASE_ARCHIVE_EXCLUDED_DIRECTORIES as $directory) {
        if (str_starts_with($path, $directory . '/')) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<string> $entries Raw `git ls-tree -r` entries: "<mode> <type> <object>\t<path>".
 * @return array{inventory: list<string>, violations: list<string>} Inventory lines "<mode> <blob> <path>".
 */
function releaseArchiveInventory(array $entries): array
{
    $inventory = [];
    $violations = [];
    foreach ($entries as $entry) {
        if (preg_match('/\A([0-7]{6}) (\w+) ([0-9a-f]{40,64})\t(.+)\z/s', $entry, $parts) !== 1) {
            $violations[] = 'unrecognized tree entry: ' . $entry;

            continue;
        }

        [, $mode, $type, $object, $path] = $parts;
        if (preg_match('/[\s"\\\\]/', $path) === 1) {
            $violations[] = 'unsupported tracked path: ' . $path;

            continue;
        }

        if (releaseArchiveIsExcluded($path)) {
            continue;
        }

        foreach (releaseArchiveProhibitedPathReasons($path) as $reason) {
            $violations[] = sprintf('prohibited distribution path: %s (%s)', $path, $reason);
        }

        if ($type !== 'blob' || ($mode !== '100644' && $mode !== '100755')) {
            $violations[] = sprintf('distributed path is not a regular file: %s (mode %s)', $path, $mode);

            continue;
        }

        $inventory[] = sprintf('%s %s %s', $mode, $object, $path);
    }

    usort($inventory, static fn(string $left, string $right): int => strcmp(
        substr($left, strrpos($left, ' ') + 1),
        substr($right, strrpos($right, ' ') + 1),
    ));

    return ['inventory' => $inventory, 'violations' => $violations];
}

if (PHP_SAPI === 'cli' && is_string($_SERVER['SCRIPT_FILENAME'] ?? null) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $input = stream_get_contents(STDIN);
    $result = releaseArchiveInventory(array_values(array_filter(explode("\0", $input === false ? '' : $input), static fn(string $entry): bool => $entry !== '')));
    foreach ($result['violations'] as $violation) {
        fwrite(STDERR, $violation . "\n");
    }

    if ($result['violations'] !== []) {
        exit(1);
    }

    foreach ($result['inventory'] as $line) {
        echo $line, "\n";
    }
}
