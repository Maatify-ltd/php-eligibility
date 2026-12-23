<?php

declare(strict_types=1);

/*
 * Database-independent helpers for tools/smoke-examples.php: example
 * discovery, child-process execution, per-example failure, follow-up steps
 * that keep an earlier failure, cleanup of the tool-owned isolated root, and
 * the final outcome.
 */

namespace Maatify\Eligibility\Tools;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/**
 * Returns the sorted basenames of the runnable examples in a directory.
 *
 * @return list<string>
 *
 * @throws RuntimeException When the directory cannot be read or has no example.
 */
function smokeExampleInventory(string $directory): array
{
    $examples = is_dir($directory) ? glob($directory . '/*.php') : false;
    if ($examples === false) {
        throw new RuntimeException('Could not discover examples in ' . $directory);
    }

    if ($examples === []) {
        throw new RuntimeException('No runnable example was found in ' . $directory);
    }

    $names = array_map('basename', $examples);
    sort($names, SORT_STRING);

    return $names;
}

/**
 * Runs a command and returns its exit code with standard output and standard
 * error. Both pipes are drained together, so a child that fills either pipe
 * cannot block on the other. A failed wait or read fails closed: the pipes are
 * closed, the child is terminated and reaped, and the error keeps the output
 * read so far.
 *
 * The $wait and $read parameters exist only so tests can inject a failed wait
 * or read deterministically; callers use the defaults.
 *
 * @param list<string> $command
 * @param (callable(list<resource>): (int|false))|null $wait
 * @param (callable(resource): (string|false))|null $read
 * @return array{code: int, output: string}
 *
 * @throws RuntimeException When the process cannot be started, waited on, or read.
 */
function smokeRunProcess(array $command, string $cwd, ?callable $wait = null, ?callable $read = null): array
{
    $wait ??= smokeWaitForOutput(...);
    $read ??= smokeReadOutput(...);

    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, getenv());
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start ' . json_encode($command, JSON_THROW_ON_ERROR));
    }

    $open = [1 => $pipes[1], 2 => $pipes[2]];
    $buffers = [1 => '', 2 => ''];
    $failure = null;
    $code = -1;

    try {
        foreach ($open as $pipe) {
            if (!stream_set_blocking($pipe, false)) {
                throw new RuntimeException('Could not make the output of ' . $command[0] . ' non-blocking');
            }
        }

        while ($open !== []) {
            if ($wait(array_values($open)) === false) {
                throw new RuntimeException('Could not wait for the output of ' . $command[0]);
            }

            foreach ($open as $stream => $pipe) {
                $chunk = $read($pipe);
                if ($chunk === false) {
                    throw new RuntimeException('Could not read the output of ' . $command[0]);
                }

                $buffers[$stream] .= $chunk;
                if (feof($pipe)) {
                    fclose($pipe);
                    unset($open[$stream]);
                }
            }
        }
    } catch (Throwable $readFailure) {
        $failure = $readFailure;
    } finally {
        foreach ($open as $pipe) {
            fclose($pipe);
        }

        if ($failure !== null) {
            proc_terminate($process);
        }

        $code = proc_close($process);
    }

    if ($failure !== null) {
        throw new RuntimeException(
            $failure->getMessage() . ' (child exit ' . $code . ")\n" . $buffers[1] . $buffers[2],
            0,
            $failure,
        );
    }

    return ['code' => $code, 'output' => $buffers[1] . $buffers[2]];
}

/**
 * Waits up to five seconds for output on any of the streams.
 *
 * @param list<resource> $streams
 */
function smokeWaitForOutput(array $streams): int|false
{
    $write = null;
    $except = null;

    return stream_select($streams, $write, $except, 5);
}

/**
 * Reads the available output of a non-blocking pipe.
 *
 * @param resource $pipe
 */
function smokeReadOutput($pipe): string|false
{
    return fread($pipe, 65536);
}

/**
 * Returns the failure of one example run, or null when it passed: a nonzero
 * exit, or a SKIP line in canonical smoke mode.
 *
 * @param array{code: int, output: string} $result
 */
function smokeExampleFailure(string $example, array $result): ?string
{
    if ($result['code'] !== 0) {
        return $example . ' exited ' . $result['code'] . "\n" . $result['output'];
    }

    if (preg_match('/^SKIP:/m', $result['output']) === 1) {
        return $example . ' unexpectedly emitted SKIP in canonical smoke mode.';
    }

    return null;
}

/**
 * Runs a follow-up step, such as clearing database state, after a step that
 * may already have failed. A follow-up failure never replaces the earlier
 * failure: it is appended to it, and it is only thrown when there was none.
 *
 * @param callable(): void $followUp
 *
 * @throws Throwable The follow-up failure when there is no earlier failure.
 */
function smokeFollowUp(?string $failure, callable $followUp, string $step): ?string
{
    try {
        $followUp();
    } catch (Throwable $followUpFailure) {
        if ($failure === null) {
            throw $followUpFailure;
        }

        return $failure . "\n" . $step . ' also failed: ' . $followUpFailure::class . ': ' . $followUpFailure->getMessage();
    }

    return $failure;
}

/**
 * Removes a directory tree that the smoke tool created and reports whether it
 * no longer exists. Every failed removal is reported, not ignored.
 */
function smokeRemoveOwnedTree(string $path): bool
{
    if (!file_exists($path) && !is_link($path)) {
        return true;
    }

    $removed = true;
    if (is_dir($path) && !is_link($path)) {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry instanceof SplFileInfo) {
                $removed = (($entry->isDir() && !$entry->isLink()) ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname())) && $removed;
            }
        }

        $removed = @rmdir($path) && $removed;
    } else {
        $removed = @unlink($path);
    }

    clearstatcache();

    return $removed && !file_exists($path) && !is_link($path);
}

/**
 * Attempts the removal of the isolated root and returns null when it is gone,
 * or the diagnostic of the failed removal. An exception from the removal, such
 * as an unreadable nested directory, is returned as a diagnostic instead of
 * escaping, so it cannot hide an earlier failure.
 *
 * @param callable(): bool $remove
 */
function smokeCleanupFailure(callable $remove, string $isolatedRoot): ?string
{
    try {
        if ($remove()) {
            return null;
        }

        return 'Could not remove the isolated example root ' . $isolatedRoot;
    } catch (Throwable $failure) {
        return 'Could not remove the isolated example root ' . $isolatedRoot . ': ' . $failure::class . ': ' . $failure->getMessage();
    }
}

/**
 * Decides the smoke outcome. A primary failure is always reported first and
 * keeps the run failed; a cleanup failure fails an otherwise passing run.
 *
 * @return array{code: int, errors: list<string>}
 */
function smokeOutcome(?string $primaryFailure, ?string $cleanupFailure): array
{
    $errors = [];
    if ($primaryFailure !== null) {
        $errors[] = $primaryFailure;
    }

    if ($cleanupFailure !== null) {
        $errors[] = $cleanupFailure;
    }

    return ['code' => $errors === [] ? 0 : 1, 'errors' => $errors];
}
