<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

use function Maatify\Eligibility\Tools\packagePhpSourceFiles;
use function Maatify\Eligibility\Tools\packagePhpSourceRoots;

require_once __DIR__ . '/tools/php-source-directories.php';

// Normative baseline: PHP-FIG PER Coding Style 3.1. `@PER-CS3x0` is the newest
// preset the fixer provides; tools/php-style-supplement.php, run by the same
// `composer check:style` command, verifies the 3.1 obligations this preset
// does not. Use the same discovered files as the standalone syntax lint.
$finder = Finder::create()->append(packagePhpSourceFiles(packagePhpSourceRoots(__DIR__)));

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PER-CS3x0' => true,
        // PER Coding Style 3.1 section 5.2 accepts any clear fall-through
        // comment; this rule accepts only "no break". The supplement verifies
        // termination or a clear comment for every non-empty case instead.
        'no_break_comment' => false,
    ])
    ->setFinder($finder);
