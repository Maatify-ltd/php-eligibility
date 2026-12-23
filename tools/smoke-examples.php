<?php

declare(strict_types=1);

/*
 * Standalone example smoke for maatify/php-eligibility, run by
 * `tools/run-integration.sh examples` against the repository-owned MySQL
 * fixture.
 *
 * Each example runs from an isolated copy of the package whose Composer
 * autoload is installed with --no-dev, so it proves the production autoload
 * rather than the development vendor directory with test namespaces. The
 * examples discovered in the source tree must all be present in the isolated
 * root and all run. The isolated root is removed before any PASS result, and a
 * failed removal, including one that throws, fails the run without hiding an
 * earlier failure. Clearing state after a failed example never replaces that
 * example's failure.
 */

use function Maatify\Eligibility\Tools\smokeCleanupFailure;
use function Maatify\Eligibility\Tools\smokeExampleFailure;
use function Maatify\Eligibility\Tools\smokeExampleInventory;
use function Maatify\Eligibility\Tools\smokeFollowUp;
use function Maatify\Eligibility\Tools\smokeOutcome;
use function Maatify\Eligibility\Tools\smokeRemoveOwnedTree;
use function Maatify\Eligibility\Tools\smokeRunProcess;

require_once __DIR__ . '/smoke-examples-support.php';

$root = dirname(__DIR__);
$isolated = null;
$primaryFailure = null;
$summary = null;

try {
    foreach (['ELIGIBILITY_DB_HOST', 'ELIGIBILITY_DB_PORT', 'ELIGIBILITY_DB_NAME', 'ELIGIBILITY_DB_USER', 'ELIGIBILITY_DB_PASSWORD'] as $name) {
        requiredEnvironment($name);
    }

    $expected = smokeExampleInventory($root . '/examples');
    $isolated = sys_get_temp_dir() . '/eligibility-examples-' . bin2hex(random_bytes(6));
    if (!mkdir($isolated, 0o700)) {
        $isolated = null;

        throw new RuntimeException('Could not create the isolated example root.');
    }

    installProductionRoot($root, $isolated);
    $actual = smokeExampleInventory($isolated . '/examples');
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf(
            'The isolated example root has %s instead of the source examples %s.',
            implode(', ', $actual),
            implode(', ', $expected),
        ));
    }

    $bootstrap = connect();
    $schema = file_get_contents($root . '/schema/eligibility_rules.sql');
    if ($schema === false) {
        throw new RuntimeException('Could not read the package schema asset.');
    }
    $bootstrap->exec($schema);
    clearState($bootstrap);
    $passed = 0;
    foreach ($actual as $example) {
        $pdo = connect();
        clearState($pdo);
        $result = smokeRunProcess([PHP_BINARY, $isolated . '/examples/' . $example], $isolated);
        $exampleFailure = smokeFollowUp(
            smokeExampleFailure($example, $result),
            static function () use ($pdo): void {
                clearState($pdo);
            },
            'Clearing the example state after ' . $example,
        );
        if ($exampleFailure !== null) {
            throw new RuntimeException($exampleFailure);
        }
        $passed++;
        echo 'EXAMPLE_PASS=' . $example . PHP_EOL;
    }
    clearState(connect());
    $summary = sprintf("EXAMPLES_RESULT=PASS DISCOVERED=%d PASSED=%d UNEXPECTED_SKIP=0 RESIDUE=PASS\n", count($expected), $passed);
} catch (Throwable $failure) {
    $primaryFailure = $failure->getMessage();
}

$outcome = smokeOutcome(
    $primaryFailure,
    $isolated === null ? null : smokeCleanupFailure(static fn(): bool => smokeRemoveOwnedTree($isolated), $isolated),
);
foreach ($outcome['errors'] as $error) {
    fwrite(STDERR, 'EXAMPLES_ERROR=' . $error . PHP_EOL);
}
if ($outcome['code'] === 0 && $summary !== null) {
    echo 'EXAMPLES_CLEANUP=PASS' . PHP_EOL;
    echo $summary;
}
exit($outcome['code']);

/**
 * Copies the distributed runtime paths into the isolated root, installs its
 * Composer dependencies without development packages, and proves the
 * production-only autoload mapping.
 *
 * @throws RuntimeException When copying, installation, or the autoload check fails.
 */
function installProductionRoot(string $root, string $isolated): void
{
    if (!copy($root . '/composer.json', $isolated . '/composer.json')) {
        throw new RuntimeException('Could not copy composer.json into the isolated example root.');
    }
    foreach (['src', 'schema', 'examples'] as $directory) {
        copyTree($root . '/' . $directory, $isolated . '/' . $directory);
    }
    $install = smokeRunProcess(['composer', 'install', '--no-dev', '--no-interaction', '--no-progress', '--prefer-dist', '--no-plugins', '--no-scripts'], $isolated);
    if ($install['code'] !== 0) {
        throw new RuntimeException("composer install --no-dev failed in the isolated example root\n" . $install['output']);
    }
    $installed = json_decode((string) file_get_contents($isolated . '/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($installed) || ($installed['dev'] ?? null) !== false || ($installed['dev-package-names'] ?? []) !== []) {
        throw new RuntimeException('The isolated example root contains development packages.');
    }
    $psr4 = require $isolated . '/vendor/composer/autoload_psr4.php';
    if (!is_array($psr4) || array_key_exists('Maatify\\Eligibility\\Tests\\', $psr4) || !array_key_exists('Maatify\\Eligibility\\', $psr4)) {
        throw new RuntimeException('The isolated example root does not use the production autoload mapping.');
    }
    echo 'EXAMPLES_AUTOLOAD=PRODUCTION_ONLY' . PHP_EOL;
}

/**
 * @throws RuntimeException When a directory or file cannot be copied.
 */
function copyTree(string $source, string $target): void
{
    if (!mkdir($target, 0o700, true) && !is_dir($target)) {
        throw new RuntimeException('Could not create ' . $target);
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($entries as $entry) {
        if (!$entry instanceof SplFileInfo) {
            continue;
        }
        $destination = $target . '/' . substr($entry->getPathname(), strlen($source) + 1);
        if ($entry->isDir()) {
            if (!mkdir($destination, 0o700) && !is_dir($destination)) {
                throw new RuntimeException('Could not create ' . $destination);
            }
        } elseif (!copy($entry->getPathname(), $destination)) {
            throw new RuntimeException('Could not copy ' . $entry->getPathname());
        }
    }
}

/**
 * @throws RuntimeException When the variable is missing or empty.
 */
function requiredEnvironment(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        throw new RuntimeException('Missing required example environment variable: ' . $name);
    }
    return $value;
}

function connect(): PDO
{
    return new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', requiredEnvironment('ELIGIBILITY_DB_HOST'), requiredEnvironment('ELIGIBILITY_DB_PORT'), requiredEnvironment('ELIGIBILITY_DB_NAME')),
        requiredEnvironment('ELIGIBILITY_DB_USER'),
        requiredEnvironment('ELIGIBILITY_DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
    );
}

function clearState(PDO $pdo): void
{
    $pdo->exec('DELETE FROM `maa_eligibility_rules`');
    $pdo->exec('DELETE FROM `maa_eligibility_subject_locks`');
}
