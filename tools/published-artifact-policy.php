<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tools;

use FilesystemIterator;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/*
 * Published Artifact Verification (PAV) policy for one installed package.
 *
 * Compares what Composer installed from the public registry with the archive of
 * the release-qualified commit. It reads local files only, so tests need no
 * network. tools/verify-published-artifact.sh performs the installation.
 */

const PUBLISHED_ARTIFACT_PACKAGE = 'maatify/php-eligibility';

/**
 * @param string $installedJson Contents of vendor/composer/installed.json.
 * @param string $composerDirectory Directory of that file; `install-path` is relative to it.
 * @param string $version Exact published version.
 * @param string $qualifiedSha Full release-qualified commit SHA.
 * @param string $qualifiedRoot Extracted Git archive of that commit.
 * @param string $installedRoot Installed package directory.
 * @return list<string> Reasons that publication integrity is not proven.
 */
function publishedArtifactViolations(string $installedJson, string $composerDirectory, string $version, string $qualifiedSha, string $qualifiedRoot, string $installedRoot): array
{
    try {
        $installed = json_decode($installedJson, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        return ['installed.json is not valid JSON: ' . $exception->getMessage()];
    }

    $packages = is_array($installed) && is_array($installed['packages'] ?? null) ? $installed['packages'] : [];
    $matches = array_values(array_filter(
        $packages,
        static fn(mixed $package): bool => is_array($package) && ($package['name'] ?? null) === PUBLISHED_ARTIFACT_PACKAGE,
    ));
    if (count($matches) !== 1) {
        return [sprintf('installed.json must list %s exactly once', PUBLISHED_ARTIFACT_PACKAGE)];
    }

    $package = $matches[0];
    $violations = [];
    $installedVersion = $package['version'] ?? null;
    if ($installedVersion !== $version && $installedVersion !== 'v' . $version) {
        $violations[] = sprintf('installed version is %s instead of %s', json_encode($installedVersion), $version);
    }

    if (($package['installation-source'] ?? null) !== 'dist') {
        $violations[] = sprintf('installation source is %s instead of "dist"', json_encode($package['installation-source'] ?? null));
    }

    $dist = is_array($package['dist'] ?? null) ? $package['dist'] : [];
    foreach (['type', 'url'] as $field) {
        if (!is_string($dist[$field] ?? null) || trim($dist[$field]) === '') {
            $violations[] = sprintf('dist %s is %s, so the delivered distribution is not identified', $field, json_encode($dist[$field] ?? null));
        }
    }
    if (($dist['mirrors'] ?? []) !== []) {
        $violations[] = 'dist lists mirrors, so the URL that served the package is ambiguous';
    }

    $installPath = $package['install-path'] ?? null;
    $resolvedPath = is_string($installPath) && $installPath !== '' ? realpath($composerDirectory . '/' . $installPath) : false;
    if ($resolvedPath === false || $resolvedPath !== realpath($installedRoot)) {
        $violations[] = sprintf('install path %s is not the inspected package directory', json_encode($installPath, JSON_UNESCAPED_SLASHES));
    }

    foreach (['dist', 'source'] as $representation) {
        $metadata = $package[$representation] ?? null;
        $reference = is_array($metadata) ? ($metadata['reference'] ?? null) : null;
        if ($representation === 'source' && $metadata === null) {
            continue;
        }

        if ($reference !== $qualifiedSha) {
            $violations[] = sprintf('%s reference is %s instead of the qualified commit %s', $representation, json_encode($reference), $qualifiedSha);
        }
    }

    $qualifiedFiles = publishedArtifactHashes($qualifiedRoot);
    $installedFiles = publishedArtifactHashes($installedRoot);
    if ($qualifiedFiles === []) {
        $violations[] = 'the qualified archive contains no files';
    }

    foreach ($qualifiedFiles as $path => $hash) {
        if (!array_key_exists($path, $installedFiles)) {
            $violations[] = 'missing from the published package: ' . $path;
        } elseif ($installedFiles[$path] !== $hash) {
            $violations[] = 'differs from the qualified archive: ' . $path;
        }
    }

    foreach (array_keys(array_diff_key($installedFiles, $qualifiedFiles)) as $path) {
        $violations[] = 'not part of the qualified archive: ' . $path;
    }

    return $violations;
}

/**
 * Describes an accepted package from Composer's own metadata and the installed
 * files, so that the output alone can be retained after the root is deleted.
 * PAV_CONTENT_SHA256 is the SHA-256 of all PAV_FILE values, one per line.
 */
function publishedArtifactEvidence(string $installedJson, string $installedRoot): string
{
    $installed = json_decode($installedJson, true, 512, JSON_THROW_ON_ERROR);
    $packages = is_array($installed) && is_array($installed['packages'] ?? null) ? $installed['packages'] : [];
    $evidence = [];
    foreach ($packages as $package) {
        if (!is_array($package) || ($package['name'] ?? null) !== PUBLISHED_ARTIFACT_PACKAGE) {
            continue;
        }

        $dist = is_array($package['dist'] ?? null) ? $package['dist'] : [];
        $source = is_array($package['source'] ?? null) ? $package['source'] : [];
        $evidence = [
            'PAV_PACKAGE' => $package['name'],
            'PAV_VERSION' => $package['version'] ?? null,
            'PAV_INSTALLATION_SOURCE' => $package['installation-source'] ?? null,
            'PAV_DIST_TYPE' => $dist['type'] ?? null,
            'PAV_DIST_URL' => $dist['url'] ?? null,
            'PAV_DIST_REFERENCE' => $dist['reference'] ?? null,
            'PAV_DIST_SHASUM' => $dist['shasum'] ?? null,
            'PAV_SOURCE_TYPE' => $source['type'] ?? null,
            'PAV_SOURCE_URL' => $source['url'] ?? null,
            'PAV_SOURCE_REFERENCE' => $source['reference'] ?? null,
            'PAV_INSTALL_PATH' => $package['install-path'] ?? null,
        ];
    }

    $output = '';
    foreach ($evidence as $name => $value) {
        $output .= $name . '=' . (is_string($value) && $value !== '' ? $value : '(not exposed)') . "\n";
    }

    $files = '';
    foreach (publishedArtifactHashes($installedRoot) as $path => $hash) {
        $files .= $hash . '  ' . $path . "\n";
        $output .= 'PAV_FILE=' . $hash . '  ' . $path . "\n";
    }

    return $output
        . 'PAV_INSTALLED_ROOT=' . realpath($installedRoot) . "\n"
        . 'PAV_FILES_MATCHED=' . substr_count($files, "\n") . "\n"
        . 'PAV_CONTENT_SHA256=' . hash('sha256', $files) . "\n";
}

/** @return array<string, string> SHA-256 by relative path; a symbolic link never matches a file. */
function publishedArtifactHashes(string $root): array
{
    if (!is_dir($root)) {
        return [];
    }

    $hashes = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file instanceof SplFileInfo) {
            $path = substr($file->getPathname(), strlen(rtrim($root, '/')) + 1);
            $hashes[$path] = $file->isLink() ? 'symbolic link' : (string) hash_file('sha256', $file->getPathname());
        }
    }
    ksort($hashes, SORT_STRING);

    return $hashes;
}

/** Runs the policy when this file is the CLI entry point. */
function publishedArtifactCli(mixed $argv): int
{
    $arguments = is_array($argv) ? array_values(array_filter(array_slice($argv, 1), is_string(...))) : [];
    if (count($arguments) !== 5) {
        fwrite(STDERR, "Usage: php tools/published-artifact-policy.php <installed.json> <version> <sha> <qualified-root> <installed-root>\n");

        return 2;
    }

    $installedJson = is_file($arguments[0]) ? file_get_contents($arguments[0]) : false;
    if ($installedJson === false) {
        fwrite(STDERR, "PAV violation: installed.json could not be read\n");

        return 1;
    }

    $violations = publishedArtifactViolations($installedJson, dirname($arguments[0]), $arguments[1], $arguments[2], $arguments[3], $arguments[4]);
    foreach ($violations as $violation) {
        fwrite(STDERR, 'PAV violation: ' . $violation . "\n");
    }

    if ($violations !== []) {
        return 1;
    }

    fwrite(STDOUT, publishedArtifactEvidence($installedJson, $arguments[4]));

    return 0;
}

if (PHP_SAPI === 'cli' && is_string($_SERVER['SCRIPT_FILENAME'] ?? null) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(publishedArtifactCli($_SERVER['argv'] ?? null));
}
