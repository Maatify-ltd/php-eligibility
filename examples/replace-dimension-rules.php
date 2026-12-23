<?php

declare(strict_types=1);

use Maatify\Eligibility\ValueObject\Subject;
use Maatify\Eligibility\Management\Command\CleanupSubjectCommand;
use Maatify\Eligibility\Management\ValueObject\DesiredRule;
use Maatify\Eligibility\Management\ValueObject\DesiredRuleCollection;
use Maatify\Eligibility\Management\Command\ReplaceDimensionRulesCommand;
use Maatify\Eligibility\Management\Criteria\RuleCriteria;
use Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\PhpPersistence\Pagination\Criteria\PageRequest;

require __DIR__ . '/../vendor/autoload.php';

function connectReplacementDatabaseOrSkip(): PDO
{
    $required = [
        'ELIGIBILITY_DB_HOST',
        'ELIGIBILITY_DB_PORT',
        'ELIGIBILITY_DB_NAME',
        'ELIGIBILITY_DB_USER',
        'ELIGIBILITY_DB_PASSWORD',
    ];
    $missing = array_values(array_filter(
        $required,
        static fn(string $name): bool => getenv($name) === false || getenv($name) === '',
    ));

    if ($missing !== []) {
        fwrite(STDOUT, sprintf(
            "SKIP: set %s to run this example against a MySQL-compatible database.\n",
            implode(', ', $missing),
        ));
        exit(0);
    }

    $host = (string) getenv('ELIGIBILITY_DB_HOST');
    $databaseName = (string) getenv('ELIGIBILITY_DB_NAME');
    if (!in_array($host, ['127.0.0.1', 'localhost'], true)) {
        fwrite(STDOUT, "SKIP: ELIGIBILITY_DB_HOST must be 127.0.0.1 or localhost; refusing a non-local database.\n");
        exit(0);
    }
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_]*_test$/D', $databaseName) !== 1) {
        fwrite(STDOUT, "SKIP: ELIGIBILITY_DB_NAME must be a dedicated local test database ending in _test.\n");
        exit(0);
    }

    if (!extension_loaded('pdo_mysql')) {
        fwrite(STDOUT, "SKIP: ext-pdo_mysql is required for this persistence example.\n");
        exit(0);
    }

    $schema = file_get_contents(__DIR__ . '/../schema/eligibility_rules.sql');
    if ($schema === false) {
        throw new RuntimeException('The package schema asset could not be read.');
    }

    // The schema asset holds several statements. The runtime connection keeps
    // multi-statements off, as the Rule effect and lifecycle commands require.
    $connect = static fn(bool $multiStatements): PDO => new PDO(
        sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            (string) getenv('ELIGIBILITY_DB_HOST'),
            (string) getenv('ELIGIBILITY_DB_PORT'),
            (string) getenv('ELIGIBILITY_DB_NAME'),
        ),
        (string) getenv('ELIGIBILITY_DB_USER'),
        (string) getenv('ELIGIBILITY_DB_PASSWORD'),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            \Pdo\Mysql::ATTR_MULTI_STATEMENTS => $multiStatements,
        ],
    );
    $connect(true)->exec($schema);

    return $connect(false);
}

$pdo = connectReplacementDatabaseOrSkip();
$management = (new PdoEligibilityRuntimeFactory($pdo))->createManagementService();

$subject = new Subject('product', 'example-replacement');
$management->cleanupSubject(new CleanupSubjectCommand($subject));

$pdo->beginTransaction();
try {
    $management->replaceDimensionRules(new ReplaceDimensionRulesCommand(
        $subject,
        'country',
        new DesiredRuleCollection(
            new DesiredRule('EG', RuleEffectEnum::ALLOW),
            new DesiredRule('KW', RuleEffectEnum::ALLOW),
        ),
    ));
    $pdo->commit();
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    throw $exception;
}

$rules = $management->inspectRules(new RuleCriteria($subject, 'country'), new PageRequest());
echo "Replacement committed inside the Host-owned outer transaction:\n";
echo json_encode($rules, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
