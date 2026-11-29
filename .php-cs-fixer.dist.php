<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// Normative baseline: PHP-FIG PER Coding Style 3.1.
// @PER-CS3x0 is the stable PHP-CS-Fixer implementation of the PER 3.x family.
/** @var list<string> $directories */
$directories = require __DIR__ . '/tools/php-source-directories.php';
$finder = Finder::create()
    ->ignoreDotFiles(false)
    ->in(array_map(static fn(string $directory): string => __DIR__ . '/' . $directory, $directories))
    ->append([__FILE__]);

return (new Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PER-CS3x0' => true,
    ])
    ->setFinder($finder);
