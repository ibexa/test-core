<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Test\Core\Deprecation;

use UnexpectedValueException;

/**
 * @internal
 *
 * Which code counts as first-party when deciding who owns a deprecation raised while the container is built.
 */
enum DeprecationScope: string
{
    public const string ENV_VAR = 'IBEXA_TEST_DEPRECATION_SCOPE';

    /** The package itself, every `ibexa/*` package and services with an `ibexa` id or class. */
    case Ibexa = 'ibexa';

    /** The package itself only. */
    case Package = 'package';

    public static function fromEnvironment(): self
    {
        $value = $_ENV[self::ENV_VAR] ?? getenv(self::ENV_VAR);
        if (!is_string($value) || $value === '') {
            return self::Ibexa;
        }

        return self::tryFrom($value) ?? throw new UnexpectedValueException(sprintf(
            'Unknown %s value "%s", expected one of: "%s".',
            self::ENV_VAR,
            $value,
            implode('", "', array_column(self::cases(), 'value')),
        ));
    }
}
