<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Contracts\Test\Core\Deprecation;

use Ibexa\Contracts\Test\Core\Deprecation\DeprecationScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

#[CoversClass(DeprecationScope::class)]
final class DeprecationScopeTest extends TestCase
{
    protected function setUp(): void
    {
        self::unsetEnvironmentVariable();
    }

    protected function tearDown(): void
    {
        self::unsetEnvironmentVariable();
    }

    public function testDefaultsToIbexaScope(): void
    {
        self::assertSame(DeprecationScope::Ibexa, DeprecationScope::fromEnvironment());
    }

    public function testReadsScopeFromEnvironment(): void
    {
        $_ENV[DeprecationScope::ENV_VAR] = 'package';

        self::assertSame(DeprecationScope::Package, DeprecationScope::fromEnvironment());
    }

    public function testReadsScopeFromProcessEnvironment(): void
    {
        putenv(DeprecationScope::ENV_VAR . '=package');

        self::assertSame(DeprecationScope::Package, DeprecationScope::fromEnvironment());
    }

    public function testRejectsUnknownScope(): void
    {
        $_ENV[DeprecationScope::ENV_VAR] = 'vendor';

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Unknown IBEXA_TEST_DEPRECATION_SCOPE value "vendor", expected one of: "ibexa", "package".');

        DeprecationScope::fromEnvironment();
    }

    private static function unsetEnvironmentVariable(): void
    {
        unset($_ENV[DeprecationScope::ENV_VAR]);
        putenv(DeprecationScope::ENV_VAR);
    }
}
