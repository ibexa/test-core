<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

return static fn (Closure $function): CompilerPassInterface => new class($function) implements CompilerPassInterface {
    public function __construct(
        private readonly Closure $function
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        ($this->function)();
    }
};
