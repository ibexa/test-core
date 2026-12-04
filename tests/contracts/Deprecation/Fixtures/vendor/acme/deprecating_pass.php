<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

return new class() implements CompilerPassInterface {
    public function process(ContainerBuilder $container): void
    {
        trigger_deprecation('acme/bundle', '1.0', 'Acme compiler pass deprecation.');
    }
};
