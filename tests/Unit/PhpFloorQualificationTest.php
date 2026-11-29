<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Maatify\Eligibility\Tools\qualifiesPhpFloor;

require_once __DIR__ . '/../../tools/php-floor-policy.php';

final class PhpFloorQualificationTest extends TestCase
{
    #[Test]
    #[DataProvider('versions')]
    public function qualifiesOnlyStablePatchesInSupportedMinors(string $version, bool $expected): void
    {
        self::assertSame($expected, qualifiesPhpFloor($version));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function versions(): iterable
    {
        yield '8.4 floor' => ['8.4.27', true];
        yield '8.5 floor' => ['8.5.12', true];
        yield 'later stable patch' => ['8.5.13', true];
        yield '8.4 below floor' => ['8.4.26', false];
        yield '8.5 below floor' => ['8.5.11', false];
        yield 'RC above 8.4 floor' => ['8.4.28RC1', false];
        yield 'RC above 8.5 floor' => ['8.5.13RC1', false];
        yield 'alpha above floor' => ['8.5.13alpha1', false];
        yield 'beta above floor' => ['8.4.28beta1', false];
        yield 'development patch' => ['8.5.13-dev', false];
        yield 'unsupported minor' => ['8.6.0', false];
        yield 'undetermined patch' => ['8.5', false];
    }
}
