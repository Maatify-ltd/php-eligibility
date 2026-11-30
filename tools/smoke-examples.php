<?php

declare(strict_types=1);

$root = dirname(__DIR__);
requiredEnvironment('ELIGIBILITY_DB_HOST');
requiredEnvironment('ELIGIBILITY_DB_PORT');
requiredEnvironment('ELIGIBILITY_DB_NAME');
requiredEnvironment('ELIGIBILITY_DB_USER');
requiredEnvironment('ELIGIBILITY_DB_PASSWORD');
// Each example runs from an isolated copy of the package whose Composer
// autoload is installed with --no-dev, so it proves the production autoload
// rather than the development vendor directory with test namespaces.
$isolated = productionRoot($root);
$examples = glob($isolated . '/examples/*.php');
if ($examples === false) {
    fail('Could not discover examples.');
}
sort($examples, SORT_STRING);
$bootstrap = connect();
$schema = file_get_contents($root . '/schema/eligibility_rules.sql');
if ($schema === false) {
    fail('Could not read the package schema asset.');
}
$bootstrap->exec($schema);
clearState($bootstrap);
$passed = 0;
$skipped = 0;
foreach ($examples as $example) {
    $pdo = connect();
    clearState($pdo);
    $command = [PHP_BINARY, $example];
    $result = run($command, $isolated);
    clearState($pdo);
    if ($result['code'] !== 0) {
        fail(basename($example) . " exited {$result['code']}\n" . $result['output']);
    }
    if (preg_match('/^SKIP:/m', $result['output']) === 1) {
        $skipped++;
        fail(basename($example) . ' unexpectedly emitted SKIP in canonical smoke mode.');
    }
    $passed++;
    echo 'EXAMPLE_PASS=' . basename($example) . PHP_EOL;
}
clearState(connect());
echo sprintf("EXAMPLES_RESULT=PASS DISCOVERED=%d PASSED=%d UNEXPECTED_SKIP=%d RESIDUE=PASS\n", count($examples), $passed, $skipped);

function requiredEnvironment(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        fail('Missing required example environment variable: ' . $name);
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
/**
 * Copies the distributed runtime paths into a temporary root and installs its
 * Composer dependencies without development packages. The root is removed at
 * shutdown.
 */
function productionRoot(string $root): string
{
    $isolated = sys_get_temp_dir() . '/eligibility-examples-' . bin2hex(random_bytes(6));
    register_shutdown_function(static function () use ($isolated): void {
        removeTree($isolated);
    });
    if (!mkdir($isolated, 0o700)) {
        fail('Could not create the isolated example root.');
    }
    if (!copy($root . '/composer.json', $isolated . '/composer.json')) {
        fail('Could not copy composer.json into the isolated example root.');
    }
    foreach (['src', 'schema', 'examples'] as $directory) {
        copyTree($root . '/' . $directory, $isolated . '/' . $directory);
    }
    $install = run(['composer', 'install', '--no-dev', '--no-interaction', '--no-progress', '--prefer-dist', '--no-plugins', '--no-scripts'], $isolated);
    if ($install['code'] !== 0) {
        fail("composer install --no-dev failed in the isolated example root\n" . $install['output']);
    }
    $installed = json_decode((string) file_get_contents($isolated . '/vendor/composer/installed.json'), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($installed) || ($installed['dev'] ?? null) !== false || ($installed['dev-package-names'] ?? []) !== []) {
        fail('The isolated example root contains development packages.');
    }
    $psr4 = require $isolated . '/vendor/composer/autoload_psr4.php';
    if (!is_array($psr4) || array_key_exists('Maatify\\Eligibility\\Tests\\', $psr4) || !array_key_exists('Maatify\\Eligibility\\', $psr4)) {
        fail('The isolated example root does not use the production autoload mapping.');
    }
    echo 'EXAMPLES_AUTOLOAD=PRODUCTION_ONLY' . PHP_EOL;

    return $isolated;
}
function copyTree(string $source, string $target): void
{
    if (!mkdir($target, 0o700, true) && !is_dir($target)) {
        fail('Could not create ' . $target);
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
                fail('Could not create ' . $destination);
            }
        } elseif (!copy($entry->getPathname(), $destination)) {
            fail('Could not copy ' . $entry->getPathname());
        }
    }
}
function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        if ($entry instanceof SplFileInfo) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
    }
    rmdir($path);
}
function clearState(PDO $pdo): void
{
    $pdo->exec('DELETE FROM `maa_eligibility_rules`');
    $pdo->exec('DELETE FROM `maa_eligibility_subject_locks`');
}
/** @param list<string> $command
 *  @return array{code: int, output: string}
 */
function run(array $command, string $cwd): array
{
    /** @var array<int, resource> $pipes */
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, getenv());
    if (!is_resource($process)) {
        fail('Could not start ' . json_encode($command, JSON_THROW_ON_ERROR));
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    $output = ($stdout === false ? '' : $stdout) . ($stderr === false ? '' : $stderr);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($process), 'output' => $output];
}
function fail(string $message): never
{
    fwrite(STDERR, 'EXAMPLES_ERROR=' . $message . PHP_EOL);
    exit(1);
}
