<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Maatify\Eligibility\Management\Command\CleanupSubjectCommand;
use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\ValueObject\DesiredRule;
use Maatify\Eligibility\Management\ValueObject\DesiredRuleCollection;
use Maatify\Eligibility\Management\Command\ReplaceDimensionRulesCommand;
use Maatify\Eligibility\Management\Criteria\ActiveDimensionKeysCriteria;
use Maatify\Eligibility\Management\Criteria\RuleCriteria;
use Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory;
use Maatify\Eligibility\Evaluation\Enum\DecisionReasonEnum;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\ValueObject\RuleIdentity;
use Maatify\Eligibility\Enum\RuleLifecycleEnum;
use Maatify\Eligibility\Evaluation\ValueObject\Context;
use Maatify\Eligibility\Evaluation\ValueObject\ContextDimension;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;
use Maatify\PhpPersistence\Pagination\DTO\PageResultDTO;

$consumerRoot = dirname(__DIR__);
$autoloadPath = $consumerRoot . '/vendor/autoload.php';
if (!is_file($autoloadPath)) {
    fail('Consumer production autoload is missing.');
}

require $autoloadPath;

$packageName = 'maatify/php-eligibility';
$persistence = 'maatify/php-persistence';
if (!InstalledVersions::isInstalled($persistence) || InstalledVersions::isInstalled('maatify/persistence')) {
    fail('The consumer must install maatify/php-persistence without the legacy package.');
}

$persistenceVersion = InstalledVersions::getVersion($persistence);
$persistencePrettyVersion = InstalledVersions::getPrettyVersion($persistence);
$persistenceReference = InstalledVersions::getReference($persistence);
if ($persistenceVersion === null || preg_match('/\A1\.[0-9]+\.[0-9]+\.[0-9]+\z/', $persistenceVersion) !== 1
    || $persistencePrettyVersion === null || $persistencePrettyVersion === ''
    || $persistenceReference === null || trim($persistenceReference) === ''
) {
    fail('The consumer must resolve a stable Persistence 1.x release with a reported version and reference.');
}
printf(
    "PERSISTENCE_STABLE=%s@%s (%s)\n",
    $persistence,
    $persistencePrettyVersion,
    $persistenceReference,
);

$installedVersion = InstalledVersions::getPrettyVersion($packageName);
if ($installedVersion !== 'dev-rc2-current-source') {
    fail('Current-source Harness identity is not dev-rc2-current-source: ' . (string) $installedVersion);
}
echo "CURRENT_SOURCE_IDENTITY=PASS\n";
$packagePath = InstalledVersions::getInstallPath($packageName);
if (!is_string($packagePath) || $packagePath === '' || !is_dir($packagePath)) {
    fail('The Eligibility package was not installed as a Composer dependency.');
}
if (is_link($packagePath)) {
    fail('The Eligibility package was installed as a symlink; copied path installation is required.');
}
echo "COPIED_PACKAGE=PASS\n";

$packageRealPath = realpath($packagePath);
$sourceRealPath = realpath($packagePath . '/src');
if ($packageRealPath === false || $sourceRealPath === false) {
    fail('The installed Eligibility package path is not readable.');
}

/** @var array<string, list<string>> $productionPsr4 */
$productionPsr4 = require $consumerRoot . '/vendor/composer/autoload_psr4.php';
$autoloadedSource = $productionPsr4['Maatify\\Eligibility\\'][0] ?? null;
if (!is_string($autoloadedSource) || realpath($autoloadedSource) !== $sourceRealPath) {
    fail('Production PSR-4 autoload does not point to the installed package src/.');
}
if (isset($productionPsr4['Maatify\\Eligibility\\Tests\\'])) {
    fail('The package autoload-dev namespace is present in the consumer autoload.');
}

$schemaPath = $packageRealPath . '/schema/eligibility_rules.sql';
$schema = file_get_contents($schemaPath);
if ($schema === false) {
    fail('The documented package schema asset is missing from the installed dependency.');
}

connectToRealMysql(true)->exec($schema);
$pdo = connectToRealMysql();

$runId = getenv('ELIGIBILITY_HARNESS_RUN_ID');
$runId = is_string($runId) && $runId !== '' ? $runId : 'manual';
$subject = new Subject('consumer_harness', $runId);
$factory = new PdoEligibilityRuntimeFactory($pdo);
$management = $factory->createManagementService();
$evaluation = $factory->createEvaluationService();

assertTableEmpty($pdo, 'maa_eligibility_rules', 'Before workflow');
assertTableEmpty($pdo, 'maa_eligibility_subject_locks', 'Before workflow');
if ($management->inspectRules(new RuleCriteria($subject), new PageRequest())->filtered !== 0) {
    fail('Consumer state was not clean before the public workflow started.');
}
echo "REAL_MYSQL_PRE_RESIDUE=PASS\n";

runPublicConcurrencyProof($consumerRoot, $runId);

$management->createRule(new CreateRuleCommand(
    $subject,
    'country',
    'EG',
    RuleEffectEnum::ALLOW,
));
$management->createRule(new CreateRuleCommand(
    $subject,
    'customer_type',
    'retail',
    RuleEffectEnum::ALLOW,
));

$eligible = $evaluation->decide($subject, new Context(
    ContextDimension::fromStrings('country', 'EG'),
    ContextDimension::fromStrings('customer_type', 'retail'),
));
assertSameValue(DecisionReasonEnum::ELIGIBLE, $eligible->reasonCode, 'Initial public evaluation');

$denied = $evaluation->decide($subject, new Context(
    ContextDimension::fromStrings('country', 'KW'),
    ContextDimension::fromStrings('customer_type', 'retail'),
));
assertSameValue(DecisionReasonEnum::DENIED, $denied->reasonCode, 'Denied public evaluation');

$management->replaceDimensionRules(new ReplaceDimensionRulesCommand(
    $subject,
    'country',
    new DesiredRuleCollection(new DesiredRule('KW', RuleEffectEnum::ALLOW)),
));

$subjectJson = ['subjectType' => $subject->subjectType, 'subjectId' => $subject->subjectId];
$egyptRule = [
    'subject' => $subjectJson,
    'dimensionKey' => 'country',
    'dimensionValue' => 'EG',
    'effect' => 'allow',
    'lifecycle' => 'inactive',
];
$kuwaitRule = array_replace($egyptRule, ['dimensionValue' => 'KW', 'lifecycle' => 'active']);
$retailRule = array_replace($kuwaitRule, ['dimensionKey' => 'customer_type', 'dimensionValue' => 'retail']);

assertPublicPage(
    $management->inspectRules(new RuleCriteria($subject), new PageRequest()),
    [$egyptRule, $kuwaitRule, $retailRule],
    ['page' => 1, 'per_page' => 20, 'total' => 3, 'filtered' => 3, 'total_pages' => 1, 'has_next' => false, 'has_previous' => false],
    'Default Rule page',
);
assertPublicPage(
    $management->inspectRules(
        new RuleCriteria($subject, 'country'),
        new PageRequest(perPage: 1, sortBy: 'dimension_key', sortDirection: 'ASC'),
    ),
    [$egyptRule],
    ['page' => 1, 'per_page' => 1, 'total' => 3, 'filtered' => 2, 'total_pages' => 2, 'has_next' => true, 'has_previous' => false],
    'Explicit filtered Rule page',
);

$activeDimensions = new ActiveDimensionKeysCriteria($subject);
assertPublicPage(
    $management->inspectActiveDimensionKeys($activeDimensions, new PageRequest()),
    [['dimensionKey' => 'country'], ['dimensionKey' => 'customer_type']],
    ['page' => 1, 'per_page' => 20, 'total' => 2, 'filtered' => 2, 'total_pages' => 1, 'has_next' => false, 'has_previous' => false],
    'Default active-dimension page',
);
assertPublicPage(
    $management->inspectActiveDimensionKeys(
        $activeDimensions,
        new PageRequest(page: 2, perPage: 1, sortBy: 'dimension_key', sortDirection: 'ASC'),
    ),
    [['dimensionKey' => 'customer_type']],
    ['page' => 2, 'per_page' => 1, 'total' => 2, 'filtered' => 2, 'total_pages' => 2, 'has_next' => false, 'has_previous' => true],
    'Explicit active-dimension page',
);

assertSameValue(
    RuleLifecycleEnum::INACTIVE,
    $management->inspectRule(new RuleIdentity(
        $subject->subjectType,
        $subject->subjectId,
        'country',
        'EG',
    ))->lifecycle,
    'Replaced EG lifecycle',
);
assertSameValue(
    RuleLifecycleEnum::ACTIVE,
    $management->inspectRule(new RuleIdentity(
        $subject->subjectType,
        $subject->subjectId,
        'country',
        'KW',
    ))->lifecycle,
    'Replaced KW lifecycle',
);

$replaced = $evaluation->decide($subject, new Context(
    ContextDimension::fromStrings('country', 'KW'),
    ContextDimension::fromStrings('customer_type', 'retail'),
));
assertSameValue(DecisionReasonEnum::ELIGIBLE, $replaced->reasonCode, 'Replaced public evaluation');

$management->cleanupSubject(new CleanupSubjectCommand($subject));
if ($management->inspectRules(new RuleCriteria($subject), new PageRequest())->filtered !== 0) {
    fail('Public cleanup did not remove all Rules for the consumer Subject.');
}
assertTableEmpty($pdo, 'maa_eligibility_rules', 'After workflow');
assertTableEmpty($pdo, 'maa_eligibility_subject_locks', 'After workflow');

echo "PRODUCTION_AUTOLOAD=PASS\n";
echo "PUBLIC_WORKFLOW=PASS\n";
echo "REAL_MYSQL_POST_RESIDUE=PASS\n";
echo "REAL_MYSQL_RESIDUE=PASS\n";
echo "CONSUMER_HARNESS_RUN=" . $runId . " RESULT=PASS\n";

/** The schema asset needs multi-statements; the runtime connection keeps them off. */
function connectToRealMysql(bool $multiStatements = false): PDO
{
    $host = environment('ELIGIBILITY_HARNESS_DB_HOST');
    $portValue = environment('ELIGIBILITY_HARNESS_DB_PORT');
    if (filter_var($portValue, FILTER_VALIDATE_INT) === false) {
        fail('ELIGIBILITY_HARNESS_DB_PORT must be an integer.');
    }

    return new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, (int) $portValue, environment('ELIGIBILITY_HARNESS_DB_NAME')),
        environment('ELIGIBILITY_HARNESS_DB_USER'),
        environment('ELIGIBILITY_HARNESS_DB_PASSWORD'),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            \Pdo\Mysql::ATTR_MULTI_STATEMENTS => $multiStatements,
        ],
    );
}

function environment(string $name): string
{
    $value = getenv($name);
    if (!is_string($value) || $value === '') {
        fail('Missing required Harness database environment variable: ' . $name);
    }

    return $value;
}

function runPublicConcurrencyProof(string $consumerRoot, string $runId): void
{
    $subject = 'concurrency-' . $runId;
    /** @var array<string, string> $environment */
    $environment = getenv();
    $environment['ELIGIBILITY_HARNESS_CONCURRENCY_SUBJECT'] = $subject;
    $worker = $consumerRoot . '/bin/concurrency-worker.php';
    $a = startWorker($worker, 'a', $environment);
    try {
        awaitLine($a, 'CREATED', 20);
        echo "PUBLIC_CONCURRENCY_WORKER_A=CREATED\n";
        $b = startWorker($worker, 'b', $environment);
        try {
            awaitLine($b, 'STARTED', 20);
            fwrite($a['stdin'], "COMMIT\n");
            fflush($a['stdin']);
            awaitLine($a, 'DONE', 20);
            awaitLine($b, 'RESULT:DUPLICATE', 20);
            finishWorker($a);
            finishWorker($b);
        } finally {
            terminateWorker($b);
        }
    } finally {
        terminateWorker($a);
    }
    $proofManagement = (new PdoEligibilityRuntimeFactory(connectToRealMysql()))->createManagementService();
    $proofSubject = new Subject('consumer_harness', $subject);
    $proofRules = $proofManagement->inspectRules(new RuleCriteria($proofSubject, 'concurrency_dimension'), new PageRequest());
    if ($proofRules->filtered !== 1) {
        fail('Public concurrency proof did not leave exactly one Rule identity.');
    }
    $proofManagement->inspectRule(new RuleIdentity(
        $proofSubject->subjectType,
        $proofSubject->subjectId,
        'concurrency_dimension',
        'same-value',
    ));
    $proofManagement->cleanupSubject(new CleanupSubjectCommand($proofSubject));
    echo "PUBLIC_CONCURRENCY=PASS\n";
}

/** @param array<string, string> $environment
 *  @return array{process: resource, stdin: resource, stdout: resource, stderr: resource, buffer: string}
 */
function startWorker(string $worker, string $role, array $environment): array
{
    /** @var array<int, resource> $pipes */
    $pipes = [];
    $process = proc_open([PHP_BINARY, $worker, $role], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $environment);
    if (!is_resource($process)) {
        fail('Could not start public concurrency worker.');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    return ['process' => $process, 'stdin' => $pipes[0], 'stdout' => $pipes[1], 'stderr' => $pipes[2], 'buffer' => ''];
}

/** @param array{process: resource, stdin: resource, stdout: resource, stderr: resource, buffer: string} $worker */
function awaitLine(array &$worker, string $expected, int $seconds): void
{
    $deadline = microtime(true) + $seconds;
    while (microtime(true) < $deadline) {
        $read = [$worker['stdout'], $worker['stderr']];
        $write = null;
        $except = null;
        if (stream_select($read, $write, $except, 0, 200000) === false) {
            fail('Concurrency worker stream selection failed.');
        }
        foreach ($read as $stream) {
            $chunk = stream_get_contents($stream);
            if ($chunk !== false && $chunk !== '') {
                $worker['buffer'] .= $chunk;
            }
        }
        if (str_contains($worker['buffer'], $expected . PHP_EOL)) {
            return;
        }
        if (str_contains($worker['buffer'], 'WORKER_ERROR=')) {
            fail($worker['buffer']);
        }
    }
    fail('Timed out waiting for concurrency worker signal: ' . $expected);
}

/** @param array{process: resource, stdin: resource, stdout: resource, stderr: resource, buffer: string} $worker */
function finishWorker(array &$worker): void
{
    fclose($worker['stdin']);
    $code = proc_close($worker['process']);
    if ($code !== 0) {
        fail('Concurrency worker failed with exit code ' . $code . ': ' . $worker['buffer']);
    }
}

/** @param array{process: resource, stdin: resource, stdout: resource, stderr: resource, buffer: string} $worker */
function terminateWorker(array &$worker): void
{
    if (is_resource($worker['process'])) {
        @proc_terminate($worker['process']);
        @fclose($worker['stdin']);
        @fclose($worker['stdout']);
        @fclose($worker['stderr']);
        @proc_close($worker['process']);
    }
}

/** @phpstan-impure */
function assertTableEmpty(PDO $pdo, string $table, string $phase): void
{
    if (!in_array($table, ['maa_eligibility_rules', 'maa_eligibility_subject_locks'], true)) {
        fail('Unexpected consumer residue table.');
    }

    $statement = $pdo->query('SELECT COUNT(*) FROM `' . $table . '`');
    if ($statement === false) {
        fail(sprintf('%s residue check could not read %s.', $phase, $table));
    }

    $count = (int) $statement->fetchColumn();
    if ($count !== 0) {
        fail(sprintf('%s %s was not empty: %d rows remained.', $phase, $table, $count));
    }
}

function assertSameValue(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        fail(sprintf('%s did not match the expected public result.', $label));
    }
}

/**
 * @template T of object
 * @param PageResultDTO<T> $result
 * @param list<array<string, mixed>> $expectedData
 * @param array{page: int, per_page: int, total: int, filtered: int, total_pages: int, has_next: bool, has_previous: bool} $expectedPagination
 */
function assertPublicPage(PageResultDTO $result, array $expectedData, array $expectedPagination, string $label): void
{
    $expectedPagination += ['sort_by' => 'dimension_key', 'sort_direction' => 'ASC'];

    assertSameValue($expectedPagination, [
        'page' => $result->page,
        'per_page' => $result->perPage,
        'total' => $result->total,
        'filtered' => $result->filtered,
        'total_pages' => $result->totalPages,
        'has_next' => $result->hasNext,
        'has_previous' => $result->hasPrevious,
        'sort_by' => $result->sortBy,
        'sort_direction' => $result->sortDirection->value,
    ], $label . ' properties');

    assertSameValue(
        comparableJson(['data' => $expectedData, 'pagination' => $expectedPagination]),
        comparableJson($result),
        $label . ' JSON',
    );
}

/** Keeps JSON array order and distinguishes objects, arrays, and scalar types. */
function comparableJson(mixed $value): string
{
    $flags = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;
    $decoded = json_decode(json_encode($value, $flags), flags: JSON_THROW_ON_ERROR);

    return json_encode(sortJsonObjectMembers($decoded), $flags);
}

function sortJsonObjectMembers(mixed $value): mixed
{
    if ($value instanceof stdClass) {
        $members = get_object_vars($value);
        ksort($members, SORT_STRING);

        return (object) array_map(sortJsonObjectMembers(...), $members);
    }

    if (is_array($value)) {
        return array_map(sortJsonObjectMembers(...), $value);
    }

    return $value;
}

function fail(string $message): never
{
    fwrite(STDERR, 'CONSUMER_HARNESS_ERROR=' . $message . PHP_EOL);
    exit(1);
}
