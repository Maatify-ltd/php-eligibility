<?php

declare(strict_types=1);

use Maatify\Eligibility\Management\Command\CreateRuleCommand;
use Maatify\Eligibility\Management\ValueObject\DesiredRule;
use Maatify\Eligibility\Management\ValueObject\DesiredRuleCollection;
use Maatify\Eligibility\Management\Command\ReplaceDimensionRulesCommand;
use Maatify\Eligibility\Factory\Pdo\PdoEligibilityRuntimeFactory;
use Maatify\Eligibility\Management\Service\EligibilityManagementService;
use Maatify\Eligibility\Exception\RuleConcurrencyConflictException;
use Maatify\Eligibility\Exception\RuleIdentityConflictException;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleCommandRepository;
use Maatify\Eligibility\Management\Repository\Pdo\PdoRuleManagementQuery;
use Maatify\Eligibility\Enum\RuleEffectEnum;
use Maatify\Eligibility\Tests\Support\ConcurrencyTimeout;
use Maatify\Eligibility\Tests\Support\IntegrationDatabase;
use Maatify\Eligibility\ValueObject\Subject;
use Maatify\PhpPersistence\Transaction\Repository\PdoSavepointTransactionRunner;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/ConcurrencyTimeout.php';

/** @var mixed $rawArguments */
$rawArguments = $_SERVER['argv'] ?? [];
if (!is_array($rawArguments)) {
    throw new InvalidArgumentException('Worker arguments are unavailable.');
}

$arguments = [];
foreach (array_slice($rawArguments, 1) as $rawArgument) {
    if (!is_string($rawArgument)) {
        throw new InvalidArgumentException('Worker arguments must be strings.');
    }
    $arguments[] = $rawArgument;
}
$mode = $arguments[0] ?? '';

try {
    if ($mode === 'silent') {
        silentWorker();
        exit(0);
    }

    if ($mode === 'await-signal') {
        awaitSignal();
        writeLine('RECEIVED');
        exit(0);
    }

    $pdo = IntegrationDatabase::connect();
    $repository = new PdoRuleCommandRepository($pdo);
    $transactionRunner = new PdoSavepointTransactionRunner($pdo);

    match ($mode) {
        'hold-create' => holdCreate($pdo, $repository, $arguments),
        'create' => create($repository, $arguments),
        'hold-replace' => holdReplace($pdo, $repository, $transactionRunner, $arguments),
        'replace' => replace($pdo, $repository, $transactionRunner, $arguments),
        'replace-under' => replaceUnder($pdo, $arguments),
        'replace-lock-timeout' => replaceWithShortLockTimeout($pdo, $repository, $transactionRunner, $arguments),
        'cross-lock-deadlock' => crossLockDeadlock($pdo, $arguments),
        'create-before-statement' => createBeforeStatement($repository, $arguments),
        'hold-rule' => holdRule($pdo),
        'cross-rule-deadlock' => crossRuleDeadlock($pdo),
        'kill-waiting' => killWaiting($pdo, $arguments),
        default => throw new InvalidArgumentException('Unknown concurrency worker mode.'),
    };
} catch (Throwable $exception) {
    writeLine('ERROR:' . $exception::class . ':' . $exception->getMessage());
    exit(1);
}

/** @param list<string> $arguments */
function holdCreate(PDO $pdo, PdoRuleCommandRepository $repository, array $arguments): void
{
    $pdo->beginTransaction();
    try {
        $repository->create(createCommand($arguments));
        writeLine('CREATED');
        awaitSignal();
        $pdo->commit();
        writeLine('DONE');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}

/** @param list<string> $arguments */
function create(PdoRuleCommandRepository $repository, array $arguments): void
{
    writeLine('STARTED');
    try {
        $repository->create(createCommand($arguments));
        writeLine('RESULT:SUCCESS');
    } catch (RuleIdentityConflictException) {
        writeLine('RESULT:DUPLICATE');
    }
}

/** @param list<string> $arguments */
function holdReplace(
    PDO $pdo,
    PdoRuleCommandRepository $repository,
    PdoSavepointTransactionRunner $transactionRunner,
    array $arguments,
): void {
    $subject = subjectFromArguments($arguments);
    $pdo->beginTransaction();
    try {
        $repository->lockSubjectForMutation($subject);
        writeLine('LOCKED');
        awaitSignal();
        (new EligibilityManagementService(
            $repository,
            new PdoRuleManagementQuery($pdo),
            $repository,
            $transactionRunner,
        ))->replaceDimensionRules(
            replacementCommand($arguments),
        );
        writeLine('REPLACED');
        awaitSignal();
        $pdo->commit();
        writeLine('DONE');
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}

/** @param list<string> $arguments */
function replace(
    PDO $pdo,
    PdoRuleCommandRepository $repository,
    PdoSavepointTransactionRunner $transactionRunner,
    array $arguments,
): void {
    writeLine('STARTED');
    writeLine('ATTEMPTING_LOCK');
    (new EligibilityManagementService(
        $repository,
        new PdoRuleManagementQuery($pdo),
        $repository,
        $transactionRunner,
    ))->replaceDimensionRules(
        replacementCommand($arguments),
    );
    writeLine('DONE');
}

/**
 * Replaces through the public service at the given session isolation, inside a
 * Host transaction when the last argument is `host`.
 *
 * @param list<string> $arguments
 */
function replaceUnder(PDO $pdo, array $arguments): void
{
    $owner = array_pop($arguments);
    $isolation = array_pop($arguments);
    if (!in_array($isolation, ['REPEATABLE READ', 'READ COMMITTED'], true) || !in_array($owner, ['package', 'host'], true)) {
        throw new InvalidArgumentException('Unknown isolation level or transaction owner.');
    }

    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . $isolation);
    if ($owner === 'host') {
        $pdo->beginTransaction();
    }
    (new PdoEligibilityRuntimeFactory($pdo))->createManagementService()->replaceDimensionRules(replacementCommand($arguments));
    if ($owner === 'host') {
        $pdo->commit();
    }
    writeLine('DONE');
}

/**
 * Sets a short deterministic session lock-wait timeout, then attempts the
 * public production replacement path against a Subject already locked by
 * another connection so the real MySQL driver reports lock-wait-timeout
 * (1205), proving the typed concurrency classification end to end.
 *
 * @param list<string> $arguments
 */
function replaceWithShortLockTimeout(
    PDO $pdo,
    PdoRuleCommandRepository $repository,
    PdoSavepointTransactionRunner $transactionRunner,
    array $arguments,
): void {
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    writeLine('STARTED');
    writeLine('ATTEMPTING_LOCK');
    try {
        (new EligibilityManagementService(
            $repository,
            new PdoRuleManagementQuery($pdo),
            $repository,
            $transactionRunner,
        ))->replaceDimensionRules(
            replacementCommand($arguments),
        );
        writeLine('RESULT:UNEXPECTED_SUCCESS');
    } catch (RuleConcurrencyConflictException $exception) {
        $previous = $exception->getPrevious();
        $driverCodeLabel = 'NONE';
        if ($previous instanceof PDOException) {
            $errorInfo = $previous->errorInfo;
            $driverCode = is_array($errorInfo) ? ($errorInfo[1] ?? null) : null;
            if (is_int($driverCode) || is_string($driverCode)) {
                $driverCodeLabel = (string) $driverCode;
            }
        }

        writeLine(sprintf(
            'RESULT:CONCURRENCY:%s:%s',
            $previous !== null ? $previous::class : 'NONE',
            $driverCodeLabel,
        ));
    }
}

/**
 * Opens an outer PDO transaction owned by the worker/Host, then routes both
 * lock acquisitions through the default public Management construction and
 * service boundary (PdoEligibilityRuntimeFactory::createManagementService()
 * -> EligibilityManagementServiceInterface::replaceDimensionRules()) instead
 * of the internal RuleMutationSupportInterface directly. An empty desired
 * Rule set means the public replacement still acquires the package-owned
 * Subject coordination lock for its own Subject without creating any Rule
 * row, and the coordination lock remains held because the outer transaction
 * stays open. When both workers are pointed at each other's Subject, this
 * forms a genuine MySQL circular lock wait: the deadlock detector kills
 * exactly one transaction with driver error 1213, which the production
 * repository classifies into the typed concurrency exception through that
 * same public call, while the other worker's attempt succeeds and commits
 * both coordination locks.
 *
 * @param list<string> $arguments
 */
function crossLockDeadlock(PDO $pdo, array $arguments): void
{
    if (count($arguments) !== 5) {
        throw new InvalidArgumentException('Cross-lock deadlock worker arguments are invalid.');
    }

    $own = new Subject($arguments[1], $arguments[2]);
    $other = new Subject($arguments[3], $arguments[4]);
    $dimensionKey = 'country';

    $management = (new PdoEligibilityRuntimeFactory($pdo))->createManagementService();

    $pdo->beginTransaction();
    try {
        $management->replaceDimensionRules(new ReplaceDimensionRulesCommand(
            $own,
            $dimensionKey,
            new DesiredRuleCollection(),
        ));
        writeLine('LOCKED');
        awaitSignal();

        try {
            $management->replaceDimensionRules(new ReplaceDimensionRulesCommand(
                $other,
                $dimensionKey,
                new DesiredRuleCollection(),
            ));
            writeLine('RESULT:SUCCESS');
            $pdo->commit();
            writeLine('DONE');
        } catch (RuleConcurrencyConflictException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $previous = $exception->getPrevious();
            $driverCodeLabel = 'NONE';
            if ($previous instanceof PDOException) {
                $errorInfo = $previous->errorInfo;
                $driverCode = is_array($errorInfo) ? ($errorInfo[1] ?? null) : null;
                if (is_int($driverCode) || is_string($driverCode)) {
                    $driverCodeLabel = (string) $driverCode;
                }
            }

            writeLine(sprintf(
                'RESULT:CONCURRENCY:%s:%s',
                $previous !== null ? $previous::class : 'NONE',
                $driverCodeLabel,
            ));
        }
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $exception;
    }
}

/**
 * Forwards one MySQL connection and creates the `product/1` Rule immediately
 * before the client's n-th statement text that names the Rules table. This
 * places a concurrent create at an exact point of any command implementation.
 *
 * @param list<string> $arguments
 */
function createBeforeStatement(PdoRuleCommandRepository $repository, array $arguments): void
{
    $position = (int) ($arguments[1] ?? 0);
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $server = stream_socket_client(sprintf('tcp://%s:%s', getenv('ELIGIBILITY_TEST_DB_HOST'), getenv('ELIGIBILITY_TEST_DB_PORT')));
    if ($listener === false || $server === false) {
        throw new RuntimeException('The statement proxy could not open its sockets.');
    }
    $address = (string) stream_socket_get_name($listener, false);
    writeLine('PORT:' . substr($address, (int) strrpos($address, ':') + 1));
    $client = stream_socket_accept($listener, 10);
    if ($client === false) {
        throw new RuntimeException('The statement proxy received no connection.');
    }

    $statements = 0;
    while (true) {
        $read = [$client, $server];
        $write = null;
        $except = null;
        if ((int) stream_select($read, $write, $except, 10) === 0) {
            throw new RuntimeException('The statement proxy timed out.');
        }
        foreach ($read as $source) {
            $bytes = fread($source, 65536);
            if ($bytes === false || $bytes === '') {
                return;
            }
            if ($source === $client && str_contains($bytes, 'maa_eligibility_rules') && ++$statements === $position) {
                $repository->create(new CreateRuleCommand(new Subject('product', '1'), 'country', 'EG', RuleEffectEnum::ALLOW));
            }
            fwrite($source === $client ? $server : $client, $bytes);
        }
    }
}

/** Holds the row lock of the `product/1` Rule until the parent signals. */
function holdRule(PDO $pdo): void
{
    $pdo->beginTransaction();
    $pdo->exec(ruleUpdate('1'));
    writeLine('LOCKED');
    awaitSignal();
    $pdo->rollBack();
}

/**
 * Locks `product/1`, then waits for `product/2`, which the parent holds. The
 * extra rows make this transaction the heavier one, so MySQL ends the parent's.
 */
function crossRuleDeadlock(PDO $pdo): void
{
    $pdo->beginTransaction();
    for ($index = 0; $index < 300; $index++) {
        $pdo->exec("INSERT INTO `maa_eligibility_subject_locks` (`subject_type`, `subject_id`) VALUES ('weight', '" . $index . "')");
    }
    $pdo->exec(ruleUpdate('1'));
    writeLine('LOCKED');
    $pdo->exec(ruleUpdate('2'));
    $pdo->rollBack();
}

/**
 * Locks `product/1` and kills the given connection once it waits for that lock.
 *
 * @param list<string> $arguments
 */
function killWaiting(PDO $pdo, array $arguments): void
{
    $connection = (int) ($arguments[1] ?? 0);
    $pdo->beginTransaction();
    $pdo->exec(ruleUpdate('1'));
    writeLine('LOCKED');
    $deadline = ConcurrencyTimeout::deadline();
    while (!ConcurrencyTimeout::expired($deadline)) {
        $waiting = $pdo->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ? AND INFO LIKE '%maa_eligibility_rules%'");
        $waiting->execute([$connection]);
        if ((int) $waiting->fetchColumn() === 1) {
            $pdo->exec('KILL ' . $connection);
            break;
        }
        usleep(10_000);
    }
    $pdo->rollBack();
}

function ruleUpdate(string $subjectId): string
{
    return "UPDATE `maa_eligibility_rules` SET `effect` = 'deny' WHERE `subject_type` = 'product' AND `subject_id` = '" . $subjectId
        . "' AND `dimension_key` = 'country' AND `dimension_value` = 'EG'";
}

/** @param list<string> $arguments */
function createCommand(array $arguments): CreateRuleCommand
{
    if (count($arguments) !== 6) {
        throw new InvalidArgumentException('Create worker arguments are invalid.');
    }

    $effect = RuleEffectEnum::tryFrom($arguments[5]);
    if ($effect === null) {
        throw new InvalidArgumentException('Create worker effect is invalid.');
    }

    return new CreateRuleCommand(
        new Subject($arguments[1], $arguments[2]),
        $arguments[3],
        $arguments[4],
        $effect,
    );
}

/** @param list<string> $arguments */
function replacementCommand(array $arguments): ReplaceDimensionRulesCommand
{
    if (count($arguments) !== 5) {
        throw new InvalidArgumentException('Replacement worker arguments are invalid.');
    }

    return new ReplaceDimensionRulesCommand(
        subjectFromArguments($arguments),
        $arguments[3],
        desiredRules($arguments[4]),
    );
}

/** @param list<string> $arguments */
function subjectFromArguments(array $arguments): Subject
{
    if (count($arguments) < 3) {
        throw new InvalidArgumentException('Subject worker arguments are invalid.');
    }

    return new Subject($arguments[1], $arguments[2]);
}

function desiredRules(string $encoded): DesiredRuleCollection
{
    $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new InvalidArgumentException('Desired rules must be a JSON array.');
    }

    $desired = [];
    foreach ($decoded as $item) {
        if (!is_array($item) || count($item) !== 2) {
            throw new InvalidArgumentException('A desired worker rule must contain value and effect.');
        }

        $value = $item[0] ?? null;
        $effectValue = $item[1] ?? null;
        if (!is_string($value) || !is_string($effectValue)) {
            throw new InvalidArgumentException('Desired worker rule fields must be strings.');
        }

        $effect = RuleEffectEnum::tryFrom($effectValue);
        if ($effect === null) {
            throw new InvalidArgumentException('Desired worker rule effect is invalid.');
        }

        $desired[] = new DesiredRule($value, $effect);
    }

    return new DesiredRuleCollection(...$desired);
}

function awaitSignal(): void
{
    stream_set_blocking(STDIN, false);
    $deadline = ConcurrencyTimeout::deadline();

    while (true) {
        if (ConcurrencyTimeout::expired($deadline)) {
            throw new RuntimeException(sprintf(
                'Concurrency worker timed out waiting for its signal after %d seconds.',
                ConcurrencyTimeout::SECONDS,
            ));
        }

        [$seconds, $microseconds] = ConcurrencyTimeout::selectTimeout($deadline);
        $read = [STDIN];
        $write = null;
        $except = null;
        $ready = @stream_select($read, $write, $except, $seconds, $microseconds);
        if ($ready === false) {
            throw new RuntimeException('Concurrency worker signal polling failed.');
        }
        if ($ready === 0) {
            throw new RuntimeException(sprintf(
                'Concurrency worker timed out waiting for its signal after %d seconds.',
                ConcurrencyTimeout::SECONDS,
            ));
        }

        $signal = fgets(STDIN);
        if ($signal === false) {
            if (feof(STDIN)) {
                throw new RuntimeException('Concurrency worker input closed before its signal arrived.');
            }

            continue;
        }
        if (trim($signal) !== '') {
            return;
        }
    }
}

function writeLine(string $message): void
{
    stream_set_blocking(STDOUT, false);
    stream_set_write_buffer(STDOUT, 0);
    $payload = $message . PHP_EOL;
    $offset = 0;
    $deadline = ConcurrencyTimeout::deadline();

    while ($offset < strlen($payload)) {
        $written = fwrite(STDOUT, substr($payload, $offset));
        if ($written === false) {
            throw new RuntimeException('Concurrency worker output pipe could not be written.');
        }
        if ($written > 0) {
            $offset += $written;
            continue;
        }
        if (ConcurrencyTimeout::expired($deadline)) {
            throw new RuntimeException(sprintf(
                'Concurrency worker timed out writing output after %d seconds.',
                ConcurrencyTimeout::SECONDS,
            ));
        }

        [$seconds, $microseconds] = ConcurrencyTimeout::selectTimeout($deadline);
        $read = null;
        $write = [STDOUT];
        $except = null;
        $ready = @stream_select($read, $write, $except, $seconds, $microseconds);
        if ($ready === false) {
            throw new RuntimeException('Concurrency worker output polling failed.');
        }
        if ($ready === 0) {
            throw new RuntimeException(sprintf(
                'Concurrency worker timed out writing output after %d seconds.',
                ConcurrencyTimeout::SECONDS,
            ));
        }
    }
}

function silentWorker(): void
{
    $deadline = ConcurrencyTimeout::silentWorkerDeadline();
    while (!ConcurrencyTimeout::expired($deadline)) {
        usleep(10_000);
    }
}
