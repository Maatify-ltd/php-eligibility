<?php

declare(strict_types=1);

namespace Maatify\Eligibility\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Maatify\Eligibility\Tools\isStablePhpVersion;

require_once __DIR__ . '/../../tools/php-interpreter-policy.php';

final class PhpInterpreterPolicyTest extends TestCase
{
    #[Test]
    #[DataProvider('versions')]
    public function acceptsOnlyExactStableVersions(string $version, bool $expected): void
    {
        self::assertSame($expected, isStablePhpVersion($version));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function versions(): iterable
    {
        yield 'first patch of the minimum minor' => ['8.4.0', true];
        yield 'later patch' => ['8.5.14', true];
        yield 'later minor' => ['8.6.1', true];
        yield 'release candidate' => ['8.4.28RC1', false];
        yield 'alpha' => ['8.5.13alpha1', false];
        yield 'beta' => ['8.4.28beta1', false];
        yield 'development build' => ['8.5.13-dev', false];
        yield 'missing patch' => ['8.5', false];
        yield 'trailing line feed' => ["8.5.13\n", false];
    }
}
