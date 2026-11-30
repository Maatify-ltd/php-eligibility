<?php

declare(strict_types=1);

/*
 * Database-independent helpers for tools/smoke-examples.php: example
 * discovery, child-process execution, cleanup of the tool-owned isolated
 * root, and the final outcome.
 */

namespace Maatify\Eligibility\Tools;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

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
 * cannot block on the other.
 *
 * @param list<string> $command
 * @return array{code: int, output: string}
 *
 * @throws RuntimeException When the process cannot be started or read.
 */
function smokeRunProcess(array $command, string $cwd): array
{
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, getenv());
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start ' . json_encode($command, JSON_THROW_ON_ERROR));
    }

    $open = [1 => $pipes[1], 2 => $pipes[2]];
    $buffers = [1 => '', 2 => ''];
    foreach ($open as $pipe) {
        stream_set_blocking($pipe, false);
    }

    while ($open !== []) {
        $read = array_values($open);
        $write = null;
        $except = null;
        if (stream_select($read, $write, $except, 5) === false) {
            throw new RuntimeException('Could not read the output of ' . $command[0]);
        }

        foreach ($open as $stream => $pipe) {
            $chunk = fread($pipe, 65536);
            if ($chunk !== false && $chunk !== '') {
                $buffers[$stream] .= $chunk;
            }

            if (feof($pipe)) {
                fclose($pipe);
                unset($open[$stream]);
            }
        }
    }

    return ['code' => proc_close($process), 'output' => $buffers[1] . $buffers[2]];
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
 * Decides the smoke outcome. A primary failure is always reported first and
 * keeps the run failed; a cleanup failure fails an otherwise passing run.
 *
 * @return array{code: int, errors: list<string>}
 */
function smokeOutcome(?string $primaryFailure, bool $cleaned, string $isolatedRoot): array
{
    $errors = [];
    if ($primaryFailure !== null) {
        $errors[] = $primaryFailure;
    }

    if (!$cleaned) {
        $errors[] = 'Could not remove the isolated example root ' . $isolatedRoot;
    }

    return ['code' => $errors === [] ? 0 : 1, 'errors' => $errors];
}
