<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tools;

use InvalidArgumentException;
use JsonException;

/*
 * Release Artifact Verification (RAV) policy for one extracted package archive.
 *
 * The archive tree must already be the immutable artifact for the exact target.
 * These checks automate the deterministic presentation and Composer facts of
 * that tree. Claims whose truth depends on document context still require the
 * semantic review recorded with the qualification evidence.
 */

const RELEASE_ARTIFACT_PACKAGE = 'maatify/php-eligibility';

/**
 * Consumer-facing documents whose install commands and links describe the
 * artifact. The CHANGELOG is checked separately because it keeps release history.
 */
const RELEASE_ARTIFACT_CONSUMER_DOCUMENTS = [
    'README.md',
    'ELIGIBILITY_PACKAGE_REFERENCE.md',
    'docs/guides/USAGE_GUIDE.md',
    'llms.txt',
    'schema/README.md',
    'SECURITY.md',
    'CONTRIBUTING.md',
];

/**
 * The Composer path-repository identity documented for development access. It
 * is not a distribution target and cannot resolve from the approved registry.
 */
const RELEASE_ARTIFACT_PATH_REPOSITORY_VERSION = 'dev-local';

/**
 * Validates an exact SemVer release target and describes how Composer installs it.
 *
 * Accepts MAJOR.MINOR.PATCH with an optional `-alpha.N`, `-beta.N`, or `-rc.N`
 * pre-release identifier. Build metadata, ranges, prefixes, and stability
 * flags are rejected. `stabilityFlag` is the Composer flag a default-stability
 * root needs for the exact target (`@RC`, `@beta`, `@alpha`, or empty for a
 * Stable target); `label` is the lifecycle wording the presentation uses.
 *
 * @return array{version: string, stabilityFlag: string, label: string}
 *
 * @throws InvalidArgumentException When the target is not an exact supported SemVer version.
 */
function releaseArtifactTarget(string $version): array
{
    $pattern = '/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:-(alpha|beta|rc)\.(?:0|[1-9][0-9]*))?\z/';
    if (preg_match($pattern, $version, $parts) !== 1) {
        throw new InvalidArgumentException(sprintf('Release target must be an exact SemVer version: %s', $version));
    }

    return match ($parts[1] ?? '') {
        'rc' => ['version' => $version, 'stabilityFlag' => '@RC', 'label' => 'Release Candidate'],
        'beta' => ['version' => $version, 'stabilityFlag' => '@beta', 'label' => 'Beta'],
        'alpha' => ['version' => $version, 'stabilityFlag' => '@alpha', 'label' => 'Alpha'],
        default => ['version' => $version, 'stabilityFlag' => '', 'label' => 'Stable target'],
    };
}

/**
 * @return list<string> Violations of the Composer manifest contract.
 */
function releaseArtifactManifestViolations(string $version, string $root): array
{
    releaseArtifactTarget($version);
    $contents = releaseArtifactRead($root, 'composer.json');
    if ($contents === null) {
        return ['composer.json is missing'];
    }

    try {
        $manifest = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        return ['composer.json is not valid JSON: ' . $exception->getMessage()];
    }

    if (!is_array($manifest)) {
        return ['composer.json must contain an object'];
    }

    $violations = [];
    if (($manifest['name'] ?? null) !== RELEASE_ARTIFACT_PACKAGE) {
        $violations[] = sprintf('composer.json name must be %s', RELEASE_ARTIFACT_PACKAGE);
    }

    if (array_key_exists('version', $manifest)) {
        $violations[] = 'composer.json must not contain a version field; the release tag supplies the version';
    }

    if (($manifest['minimum-stability'] ?? 'stable') !== 'stable') {
        $violations[] = 'composer.json minimum-stability must remain stable';
    }

    $requirements = $manifest['require'] ?? [];
    if (!is_array($requirements)) {
        return [...$violations, 'composer.json require must be an object'];
    }

    foreach ($requirements as $package => $constraint) {
        if (!is_string($constraint)) {
            $violations[] = sprintf('composer.json require constraint for %s must be a string', (string) $package);
        } elseif (releaseArtifactConstraintRequiresPreRelease($constraint)) {
            $violations[] = sprintf(
                'composer.json requires a pre-release opt-in for %s (%s); consumers must resolve it with default stability',
                (string) $package,
                $constraint,
            );
        }
    }

    return $violations;
}

/**
 * @return list<string> Violations of the release-facing presentation contract.
 */
function releaseArtifactPresentationViolations(string $version, string $root): array
{
    $target = releaseArtifactTarget($version);

    return [
        ...releaseArtifactReadmeViolations($target, $root),
        ...releaseArtifactConsumerDocumentViolations($target, $root),
        ...releaseArtifactChangelogViolations($target, $root),
        ...releaseArtifactSecurityViolations($target, $root),
    ];
}

/**
 * @param array{version: string, stabilityFlag: string, label: string} $target
 * @return list<string>
 */
function releaseArtifactReadmeViolations(array $target, string $root): array
{
    $readme = releaseArtifactRead($root, 'README.md');
    if ($readme === null) {
        return ['README.md is missing'];
    }

    $version = $target['version'];
    $violations = [];
    $identity = sprintf('**Release artifact target:** `%s` (%s).', $version, $target['label']);
    if (!str_contains($readme, $identity)) {
        $violations[] = sprintf('README.md must identify the artifact with "%s"', $identity);
    }

    $state = sprintf('**Publication state at qualification:** `%s` unpublished.', $version);
    if (!str_contains($readme, $state)) {
        $violations[] = sprintf('README.md must state "%s"', $state);
    }

    foreach (releaseArtifactLines($readme) as $number => $line) {
        if (preg_match('/\*\*Published[^*]*:\*\*/', $line) === 1 && !str_contains($line, 'at qualification')) {
            $violations[] = sprintf('README.md:%d presents a live publication fact without the qualification time scope', $number);
        }

        if (preg_match_all('#img\.shields\.io/badge/(Version|Target|Install)-((?:[^-]|--)+)-#', $line, $badges, PREG_SET_ORDER) > 0) {
            foreach ($badges as $badge) {
                $value = rawurldecode(str_replace('--', '-', $badge[2]));
                if ($value !== $version) {
                    $violations[] = sprintf('README.md:%d %s badge shows %s instead of %s', $number, $badge[1], $value, $version);
                }
            }
        }
    }

    $exact = RELEASE_ARTIFACT_PACKAGE . ':' . $version . $target['stabilityFlag'];
    $hasExactCommand = false;
    foreach (releaseArtifactComposerRequireCommands($readme) as $command) {
        if ($command['install'] && $command['packages'] === [$exact]) {
            $hasExactCommand = true;
        }
    }

    if (!$hasExactCommand) {
        $violations[] = sprintf('README.md must show the exact install command "composer require %s"', $exact);
    }

    return $violations;
}

/**
 * @param array{version: string, stabilityFlag: string, label: string} $target
 * @return list<string>
 */
function releaseArtifactConsumerDocumentViolations(array $target, string $root): array
{
    $version = $target['version'];
    $exact = RELEASE_ARTIFACT_PACKAGE . ':' . $version . $target['stabilityFlag'];
    $pathIdentity = RELEASE_ARTIFACT_PACKAGE . ':' . RELEASE_ARTIFACT_PATH_REPOSITORY_VERSION;
    $violations = [];
    foreach (releaseArtifactConsumerDocuments($root) as $path => $contents) {
        foreach (releaseArtifactComposerRequireCommands($contents) as $command) {
            $mentionsPackage = array_filter(
                $command['packages'],
                static fn(string $package): bool => $package === RELEASE_ARTIFACT_PACKAGE || str_starts_with($package, RELEASE_ARTIFACT_PACKAGE . ':'),
            ) !== [];
            if (!$command['determinable'] && $mentionsPackage) {
                $violations[] = sprintf(
                    '%s:%d cannot determine the Composer command that installs %s; use an explicit composer require command',
                    $path,
                    $command['line'],
                    RELEASE_ARTIFACT_PACKAGE,
                );

                continue;
            }

            if (!$command['install']) {
                continue;
            }

            foreach ($command['packages'] as $package) {
                if ($package === RELEASE_ARTIFACT_PACKAGE || str_starts_with($package, RELEASE_ARTIFACT_PACKAGE . ':')) {
                    if ($package !== $exact && $package !== $pathIdentity) {
                        $violations[] = sprintf(
                            '%s:%d install command requests %s instead of the exact target %s',
                            $path,
                            $command['line'],
                            $package,
                            $exact,
                        );
                    }

                    continue;
                }

                $separator = strpos($package, ':');
                if ($separator !== false && releaseArtifactConstraintRequiresPreRelease(substr($package, $separator + 1))) {
                    $violations[] = sprintf(
                        '%s:%d install command adds a pre-release opt-in for %s',
                        $path,
                        $command['line'],
                        $package,
                    );
                }
            }
        }

        $quoted = preg_quote($version, '#');
        foreach (releaseArtifactLines($contents) as $number => $line) {
            if (preg_match('#/(?:tree|blob|releases/tag)/v' . $quoted . '(?![0-9A-Za-z.-])#', $line) === 1) {
                $violations[] = sprintf('%s:%d links to a v%s tag or Release that does not exist before publication', $path, $number, $version);
            }

            if (preg_match_all('#packagist\.org/packages/maatify/php-eligibility\#v([0-9A-Za-z.-]+)#', $line, $links) > 0) {
                foreach ($links[1] as $linked) {
                    if ($linked === $version) {
                        $violations[] = sprintf('%s:%d links to a Packagist page for unpublished %s', $path, $number, $version);
                    } elseif (!str_contains($line, 'at qualification')) {
                        $violations[] = sprintf(
                            '%s:%d presents published %s as a live fact without the qualification time scope',
                            $path,
                            $number,
                            $linked,
                        );
                    }
                }
            }
        }
    }

    return $violations;
}

/**
 * @param array{version: string, stabilityFlag: string, label: string} $target
 * @return list<string>
 */
function releaseArtifactChangelogViolations(array $target, string $root): array
{
    $changelog = releaseArtifactRead($root, 'CHANGELOG.md');
    if ($changelog === null) {
        return ['CHANGELOG.md is missing'];
    }

    $version = $target['version'];
    $quoted = preg_quote($version, '/');
    $violations = [];
    $releaseHeadings = [];
    $targetLine = null;
    $targetHeadings = 0;
    $lines = releaseArtifactLines($changelog);
    foreach ($lines as $number => $line) {
        if (preg_match('/\A## \[([^\]]+)\](.*)\z/', $line, $heading) !== 1) {
            if (preg_match('/\A\[' . $quoted . '\]:/', $line) === 1) {
                $violations[] = sprintf('CHANGELOG.md:%d links %s to a tag or Release before publication', $number, $version);
            }

            continue;
        }

        if ($heading[1] === 'Unreleased') {
            if ($releaseHeadings !== []) {
                $violations[] = sprintf('CHANGELOG.md:%d places [Unreleased] below a release section', $number);
            }

            continue;
        }

        $releaseHeadings[] = $heading[1];
        if ($heading[1] !== $version) {
            continue;
        }

        ++$targetHeadings;
        if ($heading[2] !== '') {
            $violations[] = sprintf('CHANGELOG.md:%d dates or decorates the unpublished %s heading', $number, $version);
        } elseif ($targetLine === null) {
            $targetLine = $number;
        }
    }

    if ($targetHeadings === 0) {
        $violations[] = sprintf('CHANGELOG.md must contain the undated heading "## [%s]"', $version);
    } elseif ($targetHeadings > 1) {
        $violations[] = sprintf('CHANGELOG.md must contain exactly one %s heading; found %d', $version, $targetHeadings);
    }

    if ($releaseHeadings !== [] && $releaseHeadings[0] !== $version) {
        $violations[] = sprintf('CHANGELOG.md newest release section must be %s; found %s', $version, $releaseHeadings[0]);
    }

    if ($targetLine !== null && !releaseArtifactSectionHasEntry($lines, $targetLine)) {
        $violations[] = sprintf('CHANGELOG.md %s section has no recorded change', $version);
    }

    return $violations;
}

/**
 * @param array{version: string, stabilityFlag: string, label: string} $target
 * @return list<string>
 */
function releaseArtifactSecurityViolations(array $target, string $root): array
{
    $security = releaseArtifactRead($root, 'SECURITY.md');
    if ($security === null) {
        return ['SECURITY.md is missing'];
    }

    $version = $target['version'];
    $violations = [];
    $identity = sprintf('This artifact targets `v%s` (%s), unpublished at qualification.', $version, $target['label']);
    if (!str_contains(releaseArtifactNormalizeWhitespace($security), $identity)) {
        $violations[] = sprintf('SECURITY.md must state "%s"', $identity);
    }

    if ($target['stabilityFlag'] !== '') {
        $noStable = 'There is no Stable release or Stable support commitment.';
        if (!str_contains(releaseArtifactNormalizeWhitespace($security), $noStable)) {
            $violations[] = sprintf('SECURITY.md must state "%s"', $noStable);
        }
    }

    $mention = '/(?<![0-9A-Za-z.-])v?' . preg_quote($version, '/') . '(?![0-9A-Za-z.-])/';
    foreach (releaseArtifactSentences($security) as $sentence) {
        if (preg_match($mention, $sentence) !== 1 || str_contains($sentence, 'unpublished')) {
            continue;
        }

        if (preg_match('/\b(?:published|supported|support line|support commitment)\b/i', $sentence) === 1) {
            $violations[] = sprintf('SECURITY.md claims publication or support for unpublished %s: %s', $version, $sentence);
        }
    }

    return $violations;
}

/**
 * Textual policy guard for pre-release patterns in a Composer constraint.
 *
 * True when the constraint contains a `@dev`, `@alpha`, `@beta`, or `@RC`
 * stability flag, a version with a `dev`, `alpha`, `beta`, `rc`, `a`, or `b`
 * suffix with or without a separator (`1.0.0-RC1`, `1.0.0RC1`), or a `dev-` branch name, anywhere in the string, including one
 * alternative of an `||` constraint. It does not run the Composer resolver
 * and does not prove whether the constraint resolves with default stability;
 * tools/simulate-candidate-install.sh provides that resolution evidence.
 */
function releaseArtifactConstraintRequiresPreRelease(string $constraint): bool
{
    return preg_match('/@(?:dev|alpha|beta|rc)\b|(?:-|(?<=[0-9])[._+]?)(?:dev|alpha|beta|rc|a|b)[0-9.]*\b|\bdev-/i', $constraint) === 1;
}

/**
 * Finds Composer invocations, including commands continued with a trailing
 * backslash and commands with global options before the subcommand. A
 * subcommand that is an unambiguous prefix of "require" (at least "req"),
 * optionally after "global", is an install command. An invocation whose
 * subcommand cannot be determined, such as a shell variable, is reported as
 * undeterminable so the caller can fail closed.
 *
 * @return list<array{line: int, packages: list<string>, install: bool, determinable: bool}>
 */
function releaseArtifactComposerRequireCommands(string $contents): array
{
    $commands = [];
    foreach (releaseArtifactLogicalLines($contents) as $number => $line) {
        if (preg_match_all('/(?<![\w\/.$-])composer(?:\.phar)?(?=\s)((?:(?!&&|\|\||[;|`]).)*)/', $line, $matches) === 0) {
            continue;
        }

        foreach ($matches[1] as $arguments) {
            $tokens = array_values(array_filter(
                array_map(static fn(string $token): string => trim($token, "'\""), preg_split('/\s+/', trim($arguments)) ?: []),
                static fn(string $token): bool => $token !== '',
            ));
            $index = releaseArtifactSkipComposerOptions($tokens, 0);
            if (($tokens[$index] ?? null) === 'global') {
                $index = releaseArtifactSkipComposerOptions($tokens, $index + 1);
            }

            $subcommand = $tokens[$index] ?? '';
            $determinable = preg_match('/\A[a-z][a-z:-]*\z/', $subcommand) === 1;
            $install = $determinable && strlen($subcommand) >= 3 && str_starts_with('require', $subcommand);
            $packages = [];
            for ($position = $index + 1; $position < count($tokens); ++$position) {
                $token = $tokens[$position];
                if ($token === '-d' || $token === '--working-dir') {
                    ++$position;
                } elseif (!str_starts_with($token, '-') && str_contains($token, '/')) {
                    $packages[] = $token;
                }
            }

            $commands[] = ['line' => $number, 'packages' => $packages, 'install' => $install, 'determinable' => $determinable];
        }
    }

    return $commands;
}

/**
 * Returns the index of the first token after leading Composer options.
 *
 * `-d` and `--working-dir` consume the following token as their value.
 *
 * @param list<string> $tokens
 */
function releaseArtifactSkipComposerOptions(array $tokens, int $index): int
{
    while (isset($tokens[$index]) && str_starts_with($tokens[$index], '-')) {
        $index += in_array($tokens[$index], ['-d', '--working-dir'], true) ? 2 : 1;
    }

    return $index;
}

/**
 * Joins lines ending with a shell continuation backslash.
 *
 * @return array<int, string> Logical lines keyed by their first one-based line number.
 */
function releaseArtifactLogicalLines(string $contents): array
{
    $logical = [];
    $start = null;
    $buffer = '';
    foreach (releaseArtifactLines($contents) as $number => $line) {
        $start ??= $number;
        $trimmed = rtrim($line);
        if (str_ends_with($trimmed, '\\')) {
            $buffer .= substr($trimmed, 0, -1) . ' ';

            continue;
        }

        $logical[$start] = $buffer . $line;
        $buffer = '';
        $start = null;
    }

    if ($start !== null) {
        $logical[$start] = $buffer;
    }

    return $logical;
}

/**
 * @return array<string, string>
 */
function releaseArtifactConsumerDocuments(string $root): array
{
    $documents = [];
    foreach (RELEASE_ARTIFACT_CONSUMER_DOCUMENTS as $path) {
        $contents = releaseArtifactRead($root, $path);
        if ($contents !== null) {
            $documents[$path] = $contents;
        }
    }

    foreach (glob($root . '/examples/*.php') ?: [] as $example) {
        $contents = file_get_contents($example);
        if ($contents !== false) {
            $documents['examples/' . basename($example)] = $contents;
        }
    }

    return $documents;
}

/**
 * Reads a regular file of the extracted archive.
 *
 * Returns null when the path is missing, is not a regular file, is a symbolic
 * link, or cannot be read. Callers that need the file (`composer.json`,
 * `README.md`, `CHANGELOG.md`, `SECURITY.md`) report null as a missing-file
 * violation. The consumer-document scan skips a null optional document; the
 * archive check in tools/check-release-archives.sh owns the required-file set.
 */
function releaseArtifactRead(string $root, string $path): ?string
{
    $file = $root . '/' . $path;
    if (!is_file($file) || is_link($file)) {
        return null;
    }

    $contents = file_get_contents($file);

    return $contents === false ? null : $contents;
}

/**
 * @return array<int, string> One-based line numbers.
 */
function releaseArtifactLines(string $contents): array
{
    $lines = [];
    foreach (explode("\n", str_replace("\r\n", "\n", $contents)) as $index => $line) {
        $lines[$index + 1] = $line;
    }

    return $lines;
}

/**
 * @param array<int, string> $lines
 */
function releaseArtifactSectionHasEntry(array $lines, int $headingLine): bool
{
    foreach ($lines as $number => $line) {
        if ($number <= $headingLine) {
            continue;
        }

        if (str_starts_with($line, '## ')) {
            return false;
        }

        if (preg_match('/\A\s*[-*] \S/', $line) === 1) {
            return true;
        }
    }

    return false;
}

function releaseArtifactNormalizeWhitespace(string $contents): string
{
    return trim((string) preg_replace('/\s+/', ' ', $contents));
}

/**
 * @return list<string>
 */
function releaseArtifactSentences(string $contents): array
{
    $sentences = [];
    foreach (preg_split('/\n\s*\n/', str_replace("\r\n", "\n", $contents)) ?: [] as $paragraph) {
        foreach (preg_split('/(?<=[.!?])\s+/', releaseArtifactNormalizeWhitespace($paragraph)) ?: [] as $sentence) {
            if ($sentence !== '') {
                $sentences[] = $sentence;
            }
        }
    }

    return $sentences;
}

/** Runs the policy for one extracted archive when this file is the CLI entry point. */
function releaseArtifactCli(mixed $argv): int
{
    $arguments = is_array($argv) ? array_values(array_slice($argv, 1)) : [];
    if (count($arguments) !== 2 || !is_string($arguments[0]) || !is_string($arguments[1])) {
        fwrite(STDERR, "Usage: php tools/release-artifact-policy.php <exact-version> <extracted-archive-root>\n");

        return 2;
    }

    try {
        $violations = [
            ...releaseArtifactManifestViolations($arguments[0], $arguments[1]),
            ...releaseArtifactPresentationViolations($arguments[0], $arguments[1]),
        ];
    } catch (InvalidArgumentException $exception) {
        fwrite(STDERR, $exception->getMessage() . "\n");

        return 2;
    }

    foreach ($violations as $violation) {
        fwrite(STDERR, 'RAV violation: ' . $violation . "\n");
    }

    return $violations === [] ? 0 : 1;
}

if (PHP_SAPI === 'cli' && is_string($_SERVER['SCRIPT_FILENAME'] ?? null) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(releaseArtifactCli($_SERVER['argv'] ?? null));
}
