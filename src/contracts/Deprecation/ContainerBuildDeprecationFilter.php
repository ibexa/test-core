<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Contracts\Test\Core\Deprecation;

use Closure;
use Composer\Autoload\ClassLoader;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Compiler\AbstractRecursivePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;

/**
 * @internal
 *
 * Drops deprecations owned by third-party code while the container is built, and passes on everything else unchanged.
 *
 * @phpstan-type TFrame array{function: string, class?: class-string, object?: object, file?: string, line?: int}
 */
final class ContainerBuildDeprecationFilter
{
    private const string FIRST_PARTY_VENDOR = 'ibexa';

    private const array TRIGGER_FUNCTIONS = ['trigger_error', 'trigger_deprecation'];

    private const string DOCTRINE_DEPRECATION_CLASS = 'Doctrine\Deprecations\Deprecation';

    private readonly string $symfonyDir;

    /** @var callable|null */
    private $previousHandler;

    public function __construct(
        private readonly string $vendorDir,
        private readonly DeprecationScope $scope = DeprecationScope::Ibexa
    ) {
        $this->symfonyDir = dirname((string)(new ReflectionClass(ContainerBuilder::class))->getFileName(), 2) . '/';
    }

    public static function forInstalledVendors(): self
    {
        return new self(
            dirname((string)(new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/',
            DeprecationScope::fromEnvironment(),
        );
    }

    /**
     * @param Closure(): void $buildContainer
     */
    public function run(Closure $buildContainer): void
    {
        $this->previousHandler = set_error_handler($this->handle(...));

        try {
            $this->invoke($buildContainer);
        } finally {
            restore_error_handler();
            $this->previousHandler = null;
        }
    }

    /**
     * @param Closure(): void $buildContainer
     */
    private function invoke(Closure $buildContainer): void
    {
        $buildContainer();
    }

    private function handle(
        int $type,
        string $message,
        string $file,
        int $line
    ): bool {
        if ($type === E_USER_DEPRECATED && $this->isOwnedByThirdParty()) {
            return true;
        }

        if ($this->previousHandler === null) {
            return false;
        }

        return (bool)($this->previousHandler)($type, $message, $file, $line);
    }

    private function isOwnedByThirdParty(): bool
    {
        /** @var list<TFrame> $frames */
        $frames = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT);
        $triggerIndex = $this->findTriggerFrameIndex($frames);
        $deprecatedCodeFile = $triggerIndex !== null ? $frames[$triggerIndex]['file'] ?? null : null;
        if ($triggerIndex === null || $deprecatedCodeFile === null || $this->isFirstPartyFile($deprecatedCodeFile)) {
            return false;
        }

        $pass = null;
        foreach ($this->getCallerFrames($frames, $triggerIndex) as $frame) {
            $object = $frame['object'] ?? null;
            if ($pass === null && $object instanceof AbstractRecursivePass) {
                $pass = $object;
            }

            $callerFile = $frame['file'] ?? null;
            if ($callerFile !== null && !$this->isSymfonyFile($callerFile)) {
                return !$this->isFirstPartyFile($callerFile);
            }
        }

        if ($pass !== null) {
            return $this->isProcessingThirdPartyService($pass);
        }

        return !$this->isSymfonyFile($deprecatedCodeFile);
    }

    /**
     * @param list<TFrame> $frames
     */
    private function findTriggerFrameIndex(array $frames): ?int
    {
        $triggerIndex = null;
        foreach ($frames as $index => $frame) {
            if (($frame['class'] ?? null) === self::class) {
                continue;
            }

            if (!$this->isTriggerFrame($frame)) {
                return $triggerIndex;
            }

            $triggerIndex = $index;
        }

        return $triggerIndex;
    }

    /**
     * @param TFrame $frame
     */
    private function isTriggerFrame(array $frame): bool
    {
        if (isset($frame['class'])) {
            return $frame['class'] === self::DOCTRINE_DEPRECATION_CLASS;
        }

        return in_array($frame['function'], self::TRIGGER_FUNCTIONS, true);
    }

    /**
     * @param list<TFrame> $frames
     *
     * @return list<TFrame>
     */
    private function getCallerFrames(
        array $frames,
        int $triggerIndex
    ): array {
        $buildContainerBodyCallIndex = count($frames);
        foreach ($frames as $index => $frame) {
            if (($frame['class'] ?? null) === self::class && $frame['function'] === 'invoke') {
                $buildContainerBodyCallIndex = $index - 2;
                break;
            }
        }

        return array_slice($frames, $triggerIndex + 1, max(0, $buildContainerBodyCallIndex - $triggerIndex - 1));
    }

    private function isProcessingThirdPartyService(AbstractRecursivePass $pass): bool
    {
        $serviceId = (new ReflectionProperty(AbstractRecursivePass::class, 'currentId'))->getValue($pass);
        if (!is_string($serviceId) || str_starts_with($serviceId, '.')) {
            return false;
        }

        $class = $this->getServiceClass($pass, $serviceId);
        $classFile = $this->scope === DeprecationScope::Package ? $this->findClassFile($class) : null;
        if ($classFile !== null) {
            return !$this->isFirstPartyFile($classFile);
        }

        return !$this->isFirstPartyName($serviceId) && ($class === null || !$this->isFirstPartyName($class));
    }

    private function findClassFile(?string $class): ?string
    {
        if ($class === null || !class_exists($class)) {
            return null;
        }

        $file = (new ReflectionClass($class))->getFileName();

        return $file !== false ? $file : null;
    }

    private function getServiceClass(
        AbstractRecursivePass $pass,
        string $serviceId
    ): ?string {
        $containerProperty = new ReflectionProperty(AbstractRecursivePass::class, 'container');
        $container = $containerProperty->isInitialized($pass) ? $containerProperty->getValue($pass) : null;
        if (!$container instanceof ContainerBuilder || !$container->hasDefinition($serviceId)) {
            return null;
        }

        try {
            $class = $container->getParameterBag()->resolveValue($container->getDefinition($serviceId)->getClass());
        } catch (ParameterNotFoundException) {
            return null;
        }

        return is_string($class) ? $class : null;
    }

    private function isFirstPartyName(string $name): bool
    {
        return str_starts_with(strtolower(ltrim($name, '\\')), self::FIRST_PARTY_VENDOR);
    }

    private function isSymfonyFile(string $file): bool
    {
        return str_starts_with($file, $this->symfonyDir) || $file === __FILE__;
    }

    private function isFirstPartyFile(string $file): bool
    {
        if ($this->isSymfonyFile($file)) {
            return false;
        }

        if (!str_starts_with($file, $this->vendorDir)) {
            return true;
        }

        return $this->scope === DeprecationScope::Ibexa
            && str_starts_with($file, $this->vendorDir . self::FIRST_PARTY_VENDOR . '/');
    }
}
