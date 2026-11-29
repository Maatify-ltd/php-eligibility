<?php

declare(strict_types=1);

/*
 * Test-owned qualification state for the Release Artifact Verification
 * regression test. The neutral target 7.8.9-rc.2 keeps the fixture independent
 * of live release documentation, tags, and the network. Every required release
 * file is present so the verifier's structural checks still apply.
 */

$target = '7.8.9-rc.2';
$published = '7.8.9-rc.1';
$install = 'composer require maatify/php-eligibility:7.8.9-rc.2@RC';

return [
    'target' => $target,
    /*
     * Invalid qualification states: replacements keyed by path, optional new
     * files, the expected violation, and whether the end-to-end verifier test
     * commits the specimen. The end-to-end set covers each mutation required by
     * the Testing Standard. Archive-only states change the distributed file set,
     * so only the end-to-end verifier can observe them.
     */
    'invalidStates' => [
        'Runtime file excluded from both producers' => [
            'edits' => ['.gitattributes' => ["/tools export-ignore\n", "/tools export-ignore\n/src/Second.php export-ignore\n"]],
            'violation' => 'missing from git archive: src/Second.php',
            'endToEnd' => true,
            'archiveOnly' => true,
        ],
        'Example excluded from both producers' => [
            'edits' => ['.gitattributes' => ["/tools export-ignore\n", "/tools export-ignore\n/examples/second.php export-ignore\n"]],
            'violation' => 'missing from git archive: examples/second.php',
            'endToEnd' => true,
            'archiveOnly' => true,
        ],
        'Example excluded from the Composer archive only' => [
            'edits' => ['composer.json' => ['"/.git"', '"/.git",' . "\n" . '            "/examples/second.php"']],
            'violation' => 'missing from composer archive: examples/second.php',
            'endToEnd' => true,
            'archiveOnly' => true,
        ],
        'Environment file in the distribution' => [
            'files' => ['.env' => "ELIGIBILITY_FIXTURE=not-a-secret\n"],
            'violation' => 'prohibited distribution path: .env',
            'endToEnd' => true,
            'archiveOnly' => true,
        ],
        'Nested private key in the distribution' => [
            'files' => ['docs/keys/fixture.pem' => "not a real key\n"],
            'violation' => 'prohibited distribution path: docs/keys/fixture.pem',
            'endToEnd' => true,
            'archiveOnly' => true,
        ],
        'README competing install command on a continued line' => [
            'edits' => ['README.md' => [$install, $install . "\ncomposer require \\\n    maatify/php-eligibility:7.8.9-rc.1@RC"]],
            'violation' => 'install command requests maatify/php-eligibility:7.8.9-rc.1@RC instead of the exact target',
            'endToEnd' => true,
        ],
        'README competing install command after a global option' => [
            'edits' => ['README.md' => [$install, $install . "\ncomposer --working-dir=. require maatify/php-eligibility:7.8.9-rc.1@RC"]],
            'violation' => 'install command requests maatify/php-eligibility:7.8.9-rc.1@RC instead of the exact target',
            'endToEnd' => true,
        ],
        'README competing install command after a separated option value' => [
            'edits' => ['README.md' => [$install, $install . "\ncomposer -d app require maatify/php-eligibility:7.8.9-rc.1@RC"]],
            'violation' => 'install command requests maatify/php-eligibility:7.8.9-rc.1@RC instead of the exact target',
            'endToEnd' => false,
        ],
        'README competing install command with an abbreviated command' => [
            'edits' => ['README.md' => [$install, $install . "\ncomposer req maatify/php-eligibility:7.8.9-rc.1@RC"]],
            'violation' => 'install command requests maatify/php-eligibility:7.8.9-rc.1@RC instead of the exact target',
            'endToEnd' => false,
        ],
        'README undeterminable Composer command' => [
            'edits' => ['README.md' => [$install, $install . "\ncomposer \$COMMAND maatify/php-eligibility:7.8.9-rc.1@RC"]],
            'violation' => 'cannot determine the Composer command that installs maatify/php-eligibility',
            'endToEnd' => false,
        ],
        'Composer manifest target version' => [
            'edits' => ['composer.json' => ['"type": "library",', "\"type\": \"library\",\n    \"version\": \"7.8.9-rc.2\","]],
            'violation' => 'composer.json must not contain a version field',
            'endToEnd' => true,
        ],
        'README wrong install target' => [
            'edits' => ['README.md' => [$install, 'composer require maatify/php-eligibility:7.8.9-rc.1@RC']],
            'violation' => 'install command requests maatify/php-eligibility:7.8.9-rc.1@RC instead of the exact target',
            'endToEnd' => true,
        ],
        'README competing install command' => [
            'edits' => ['README.md' => [$install, $install . "\ncomposer require maatify/php-eligibility:^7.8"]],
            'violation' => 'install command requests maatify/php-eligibility:^7.8 instead of the exact target',
            'endToEnd' => true,
        ],
        'README unversioned install command' => [
            'edits' => ['README.md' => [$install, $install . "\ncomposer require maatify/php-eligibility"]],
            'violation' => 'install command requests maatify/php-eligibility instead of the exact target',
            'endToEnd' => false,
        ],
        'README missing exact install command' => [
            'edits' => ['README.md' => [$install, 'composer require maatify/php-eligibility:dev-local']],
            'violation' => 'README.md must show the exact install command "composer require maatify/php-eligibility:7.8.9-rc.2@RC"',
            'endToEnd' => false,
        ],
        'README dependency pre-release opt-in' => [
            'edits' => ['README.md' => [$install, $install . ' maatify/php-persistence:1.0.0-rc.1@RC']],
            'violation' => 'install command adds a pre-release opt-in for maatify/php-persistence:1.0.0-rc.1@RC',
            'endToEnd' => false,
        ],
        'README previous identity' => [
            'edits' => ['README.md' => ['**Release artifact target:** `7.8.9-rc.2`', '**Release artifact target:** `7.8.9-rc.1`']],
            'violation' => 'README.md must identify the artifact with "**Release artifact target:** `7.8.9-rc.2` (Release Candidate)."',
            'endToEnd' => false,
        ],
        'README missing unpublished state' => [
            'edits' => ['README.md' => ['`7.8.9-rc.2` unpublished.', '`7.8.9-rc.2` available.']],
            'violation' => 'README.md must state "**Publication state at qualification:** `7.8.9-rc.2` unpublished."',
            'endToEnd' => false,
        ],
        'README previous version badge' => [
            'edits' => ['README.md' => ['Target-7.8.9--rc.2', 'Target-7.8.9--rc.1']],
            'violation' => 'Target badge shows 7.8.9-rc.1 instead of 7.8.9-rc.2',
            'endToEnd' => false,
        ],
        'README untimed live publication fact' => [
            'edits' => ['README.md' => ['**Published RC at qualification:**', '**Published RC:**']],
            'violation' => 'presents a live publication fact without the qualification time scope',
            'endToEnd' => false,
        ],
        'README Packagist page for the unpublished target' => [
            'edits' => ['README.md' => ['install the exact target:', '[install](https://packagist.org/packages/maatify/php-eligibility#v7.8.9-rc.2) the exact target:']],
            'violation' => 'links to a Packagist page for unpublished 7.8.9-rc.2',
            'endToEnd' => false,
        ],
        'README tag link before publication' => [
            'edits' => ['README.md' => ['install the exact target:', '[install](https://github.com/Maatify-ltd/php-eligibility/tree/v7.8.9-rc.2) the exact target:']],
            'violation' => 'links to a v7.8.9-rc.2 tag or Release that does not exist before publication',
            'endToEnd' => false,
        ],
        'CHANGELOG dated target heading' => [
            'edits' => ['CHANGELOG.md' => ['## [7.8.9-rc.2]', '## [7.8.9-rc.2] - 2026-02-03']],
            'violation' => 'dates or decorates the unpublished 7.8.9-rc.2 heading',
            'endToEnd' => false,
        ],
        'CHANGELOG dated duplicate after undated heading' => [
            'edits' => ['CHANGELOG.md' => ['## [7.8.9-rc.1]', "## [7.8.9-rc.2] - 2026-02-03\n\n- Duplicate.\n\n## [7.8.9-rc.1]"]],
            'violation' => 'dates or decorates the unpublished 7.8.9-rc.2 heading',
            'endToEnd' => true,
        ],
        'CHANGELOG missing target heading' => [
            'edits' => ['CHANGELOG.md' => ["## [7.8.9-rc.2]\n\n### Changed\n\n- Example change.\n\n", '']],
            'violation' => 'CHANGELOG.md must contain the undated heading "## [7.8.9-rc.2]"',
            'endToEnd' => false,
        ],
        'CHANGELOG previous release on top' => [
            'edits' => ['CHANGELOG.md' => ["## [7.8.9-rc.2]\n", "## [7.8.9-rc.1] - 2026-01-02\n\n- Earlier change.\n\n## [7.8.9-rc.2]\n"]],
            'violation' => 'newest release section must be 7.8.9-rc.2; found 7.8.9-rc.1',
            'endToEnd' => false,
        ],
        'CHANGELOG Unreleased below target' => [
            'edits' => ['CHANGELOG.md' => ["## [Unreleased]\n\n## [7.8.9-rc.2]\n\n### Changed\n\n- Example change.\n", "## [7.8.9-rc.2]\n\n### Changed\n\n- Example change.\n\n## [Unreleased]\n"]],
            'violation' => 'places [Unreleased] below a release section',
            'endToEnd' => false,
        ],
        'CHANGELOG empty target section' => [
            'edits' => ['CHANGELOG.md' => ["### Changed\n\n- Example change.\n", "### Changed\n"]],
            'violation' => 'CHANGELOG.md 7.8.9-rc.2 section has no recorded change',
            'endToEnd' => false,
        ],
        'CHANGELOG release link before publication' => [
            'edits' => ['CHANGELOG.md' => ['- Earlier change.', "- Earlier change.\n\n[7.8.9-rc.2]: https://github.com/Maatify-ltd/php-eligibility/releases/tag/v7.8.9-rc.2"]],
            'violation' => 'links 7.8.9-rc.2 to a tag or Release before publication',
            'endToEnd' => false,
        ],
        'SECURITY premature support claim' => [
            'edits' => ['SECURITY.md' => ['It is a release candidate.', 'The supported release line is `v7.8.9-rc.2`.']],
            'violation' => 'SECURITY.md claims publication or support for unpublished 7.8.9-rc.2',
            'endToEnd' => true,
        ],
        'SECURITY premature publication claim' => [
            'edits' => ['SECURITY.md' => ['It is a release candidate.', 'The latest published release is `v7.8.9-rc.2`.']],
            'violation' => 'SECURITY.md claims publication or support for unpublished 7.8.9-rc.2',
            'endToEnd' => false,
        ],
        'SECURITY missing artifact identity' => [
            'edits' => ['SECURITY.md' => ['This artifact targets `v7.8.9-rc.2`', 'This artifact targets `v7.8.9-rc.1`']],
            'violation' => 'SECURITY.md must state "This artifact targets `v7.8.9-rc.2` (Release Candidate), unpublished at qualification."',
            'endToEnd' => false,
        ],
        'SECURITY Stable support commitment' => [
            'edits' => ['SECURITY.md' => ['There is no Stable release or Stable support commitment.', 'The Stable support commitment covers this line.']],
            'violation' => 'SECURITY.md must state "There is no Stable release or Stable support commitment."',
            'endToEnd' => false,
        ],
        'Composer manifest pre-release dependency' => [
            'edits' => ['composer.json' => ['"maatify/php-persistence": "^1.0"', '"maatify/php-persistence": "1.0.0-rc.1@RC"']],
            'violation' => 'composer.json requires a pre-release opt-in for maatify/php-persistence',
            'endToEnd' => false,
        ],
        'Composer manifest lowered minimum stability' => [
            'edits' => ['composer.json' => ['"minimum-stability": "stable"', '"minimum-stability": "RC"']],
            'violation' => 'composer.json minimum-stability must remain stable',
            'endToEnd' => false,
        ],
        'Composer manifest other package' => [
            'edits' => ['composer.json' => ['"name": "maatify/php-eligibility"', '"name": "maatify/php-other"']],
            'violation' => 'composer.json name must be maatify/php-eligibility',
            'endToEnd' => false,
        ],
        'Composer manifest other version' => [
            'edits' => ['composer.json' => ['"type": "library",', "\"type\": \"library\",\n    \"version\": \"7.8.9-rc.1\","]],
            'violation' => 'composer.json must not contain a version field',
            'endToEnd' => false,
        ],
    ],
    'files' => [
        '.gitattributes' => "/.gitattributes export-ignore\n/tests export-ignore\n/tools export-ignore\n",
        'composer.json' => json_encode([
            'name' => 'maatify/php-eligibility',
            'description' => 'Release artifact verification fixture.',
            'type' => 'library',
            'license' => 'proprietary',
            'autoload' => ['psr-4' => ['Example\\' => 'src/']],
            'require' => [
                'maatify/php-persistence' => '^1.0',
                'php' => '>=8.4.27 <8.5.0 || >=8.5.12 <8.6.0',
            ],
            'archive' => ['exclude' => ['/.git']],
            'minimum-stability' => 'stable',
            'prefer-stable' => true,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        'README.md' => <<<MD
            # Example Eligibility Artifact

            [![Target](https://img.shields.io/badge/Target-7.8.9--rc.2-orange)](#status)

            ## Status

            - **Release artifact target:** `{$target}` (Release Candidate).
            - **Publication state at qualification:** `{$target}` unpublished.
            - **Published RC at qualification:** [v{$published}](https://packagist.org/packages/maatify/php-eligibility#v{$published}).

            ## Installation

            After `{$target}` is published, install the exact target:

            ```bash
            composer require maatify/php-eligibility:{$target}@RC
            ```

            For a checkout, run `composer require maatify/php-eligibility:dev-local --with-all-dependencies`.

            MD,
        'CHANGELOG.md' => <<<MD
            # Changelog

            ## [Unreleased]

            ## [{$target}]

            ### Changed

            - Example change.

            ## [{$published}] - 2026-01-02

            - Earlier change.

            MD,
        'SECURITY.md' => <<<MD
            # Security Policy

            ## Supported Versions

            This artifact targets `v{$target}` (Release Candidate), unpublished at
            qualification. The latest published release at qualification was `v{$published}`.
            It is a release candidate. There is no Stable release or Stable support commitment.

            MD,
        'LICENSE' => "Proprietary fixture license.\n",
        'CONTRIBUTING.md' => "# Contributing\n",
        'CODE_OF_CONDUCT.md' => "# Code of Conduct\n",
        'ELIGIBILITY_PACKAGE_REFERENCE.md' => "# Package Reference\n",
        'docs/guides/USAGE_GUIDE.md' => "# Usage Guide\n",
        'llms.txt' => "# Example\n",
        'schema/eligibility_rules.sql' => "CREATE TABLE example (id INT);\n",
        'schema/README.md' => "# Schema\n",
        'examples/basic.php' => "<?php\n\ndeclare(strict_types=1);\n",
        'examples/second.php' => "<?php\n\ndeclare(strict_types=1);\n\necho 'second';\n",
        'src/Example.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Example;\n\nfinal class Example {}\n",
        'src/Second.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace Example;\n\nfinal class Second {}\n",
        'tests/ExampleTest.php' => "<?php\n\ndeclare(strict_types=1);\n",
    ],
];
