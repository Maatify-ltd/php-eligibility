<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

use function Maatify\Eligibility\Tools\packagePhpSourceFiles;
use function Maatify\Eligibility\Tools\packagePhpSourceRoots;

require_once __DIR__ . '/tools/php-source-directories.php';

// Formatting baseline: the ready-made, non-risky `@PER-CS3x0` preset.
// Use the same discovered files as the standalone syntax lint.
$finder = Finder::create()->append(packagePhpSourceFiles(packagePhpSourceRoots(__DIR__)));

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PER-CS3x0' => true,
    ])
    ->setFinder($finder);
