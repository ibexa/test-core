<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Contracts\Test\Core\Deprecation;

use Closure;
use Ibexa\Contracts\Test\Core\Deprecation\ContainerBuildDeprecationFilter;
use Ibexa\Contracts\Test\Core\Deprecation\DeprecationScope;
use Ibexa\Contracts\Test\Core\IbexaTestKernel;
use Ibexa\Tests\Contracts\Test\Core\Deprecation\Fixtures\vendor\ibexa\OtherPackageService;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(ContainerBuildDeprecationFilter::class)]
final class ContainerBuildDeprecationFilterTest extends TestCase
{
    private const string FIXTURES_DIR = __DIR__ . '/Fixtures';

    private const string FIXTURES_VENDOR_DIR = self::FIXTURES_DIR . '/vendor/';

    /**
     * @param Closure(ContainerBuilder): void $configureContainer
     */
    #[DataProvider('provideThirdPartyDeprecations')]
    public function testDropsDeprecationOwnedByThirdPartyCode(Closure $configureContainer): void
    {
        self::assertSame([], $this->buildContainerAndCollectErrors($configureContainer));
    }

    /**
     * @return iterable<string, array{Closure(ContainerBuilder): void}>
     */
    public static function provideThirdPartyDeprecations(): iterable
    {
        yield 'third-party service referencing a deprecated alias' => [
            static function (ContainerBuilder $container): void {
                self::registerServiceReferencingDeprecatedAlias($container, 'acme.service', 'Acme\Service');
            },
        ];

        yield 'third-party compiler pass triggering a deprecation' => [
            static function (ContainerBuilder $container): void {
                $container->addCompilerPass(self::requireCompilerPass('vendor/acme/deprecating_pass.php'));
            },
        ];

        yield 'third-party compiler pass calling a deprecated third-party function' => [
            static function (ContainerBuilder $container): void {
                $container->addCompilerPass(self::createThirdPartyFunctionCallingPass('vendor/acme/deprecated_function.php'));
            },
        ];
    }

    /**
     * @param Closure(ContainerBuilder): void $configureContainer
     */
    #[DataProvider('provideFirstPartyDeprecations')]
    public function testPassesOnDeprecationOwnedByFirstPartyCode(
        Closure $configureContainer,
        string $expectedMessage
    ): void {
        $messages = $this->buildContainerAndCollectErrors($configureContainer);

        self::assertCount(1, $messages);
        self::assertStringContainsString($expectedMessage, $messages[0]);
    }

    /**
     * @return iterable<string, array{Closure(ContainerBuilder): void, string}>
     */
    public static function provideFirstPartyDeprecations(): iterable
    {
        yield 'first-party service referencing a deprecated alias' => [
            static function (ContainerBuilder $container): void {
                self::registerServiceReferencingDeprecatedAlias($container, 'ibexa.service', stdClass::class);
            },
            'It is being referenced by the "ibexa.service" service.',
        ];

        yield 'third-party service id with a first-party class' => [
            static function (ContainerBuilder $container): void {
                self::registerServiceReferencingDeprecatedAlias($container, 'acme.service', IbexaTestKernel::class);
            },
            'It is being referenced by the "acme.service" service.',
        ];

        yield 'hidden service referencing a deprecated alias' => [
            static function (ContainerBuilder $container): void {
                self::registerServiceReferencingDeprecatedAlias($container, '.service_locator.acme', 'Acme\Service');
            },
            'It is being referenced by the ".service_locator.acme" service.',
        ];

        yield 'first-party compiler pass triggering a deprecation' => [
            static function (ContainerBuilder $container): void {
                $container->addCompilerPass(self::createDeprecatingPass());
            },
            'First-party compiler pass deprecation.',
        ];

        yield 'first-party compiler pass calling a deprecated third-party function' => [
            static function (ContainerBuilder $container): void {
                $container->addCompilerPass(self::createFunctionCallingPass('vendor/acme/deprecated_function.php'));
            },
            'Acme deprecated function called.',
        ];

        yield 'third-party compiler pass calling a deprecated first-party function' => [
            static function (ContainerBuilder $container): void {
                $container->addCompilerPass(self::createThirdPartyFunctionCallingPass('vendor/ibexa/deprecated_function.php'));
            },
            'Ibexa deprecated function called.',
        ];
    }

    /**
     * @param Closure(ContainerBuilder): void $configureContainer
     */
    #[DataProvider('provideOtherIbexaPackageDeprecations')]
    public function testPackageScopeDropsDeprecationOwnedByOtherIbexaPackage(Closure $configureContainer): void
    {
        self::assertSame([], $this->buildContainerAndCollectErrors($configureContainer, DeprecationScope::Package));
    }

    /**
     * @return iterable<string, array{Closure(ContainerBuilder): void}>
     */
    public static function provideOtherIbexaPackageDeprecations(): iterable
    {
        yield 'other Ibexa package service referencing a deprecated alias' => [
            static function (ContainerBuilder $container): void {
                self::registerServiceReferencingDeprecatedAlias($container, 'ibexa.other.service', OtherPackageService::class);
            },
        ];

        yield 'third-party compiler pass calling a deprecated function of another Ibexa package' => [
            static function (ContainerBuilder $container): void {
                $container->addCompilerPass(self::createThirdPartyFunctionCallingPass('vendor/ibexa/deprecated_function.php'));
            },
        ];

        yield 'third-party service referencing a deprecated alias' => [
            static function (ContainerBuilder $container): void {
                self::registerServiceReferencingDeprecatedAlias($container, 'acme.service', 'Acme\Service');
            },
        ];
    }

    /**
     * @param Closure(ContainerBuilder): void $configureContainer
     */
    #[DataProvider('providePackageDeprecations')]
    public function testPackageScopePassesOnDeprecationOwnedByPackage(
        Closure $configureContainer,
        string $expectedMessage
    ): void {
        $messages = $this->buildContainerAndCollectErrors($configureContainer, DeprecationScope::Package);

        self::assertCount(1, $messages);
        self::assertStringContainsString($expectedMessage, $messages[0]);
    }

    /**
     * @return iterable<string, array{Closure(ContainerBuilder): void, string}>
     */
    public static function providePackageDeprecations(): iterable
    {
        yield 'package service referencing a deprecated alias' => [
            static function (ContainerBuilder $container): void {
                self::registerServiceReferencingDeprecatedAlias($container, 'acme.service', IbexaTestKernel::class);
            },
            'It is being referenced by the "acme.service" service.',
        ];

        yield 'Ibexa service with an unknown class referencing a deprecated alias' => [
            static function (ContainerBuilder $container): void {
                self::registerServiceReferencingDeprecatedAlias($container, 'ibexa.service', 'Ibexa\Unknown\Service');
            },
            'It is being referenced by the "ibexa.service" service.',
        ];

        yield 'hidden service referencing a deprecated alias' => [
            static function (ContainerBuilder $container): void {
                self::registerServiceReferencingDeprecatedAlias($container, '.service_locator.acme', 'Acme\Service');
            },
            'It is being referenced by the ".service_locator.acme" service.',
        ];

        yield 'package compiler pass triggering a deprecation' => [
            static function (ContainerBuilder $container): void {
                $container->addCompilerPass(self::createDeprecatingPass());
            },
            'First-party compiler pass deprecation.',
        ];

        yield 'package compiler pass calling a deprecated function of another Ibexa package' => [
            static function (ContainerBuilder $container): void {
                $container->addCompilerPass(self::createFunctionCallingPass('vendor/ibexa/deprecated_function.php'));
            },
            'Ibexa deprecated function called.',
        ];
    }

    public function testPassesOnOtherErrorsRaisedByThirdPartyCode(): void
    {
        $messages = $this->buildContainerAndCollectErrors(static function (ContainerBuilder $container): void {
            $container->addCompilerPass(self::createThirdPartyFunctionCallingPass('vendor/acme/notice_function.php'));
        });

        self::assertSame(['Acme notice.'], $messages);
    }

    public function testRestoresPreviousErrorHandlerWhenContainerBuildFails(): void
    {
        $previousHandler = static fn (): bool => true;
        set_error_handler($previousHandler);

        try {
            (new ContainerBuildDeprecationFilter(self::FIXTURES_VENDOR_DIR))->run(static function (): void {
                throw new LogicException('Container build failed.');
            });
        } catch (LogicException) {
        } finally {
            $handlerAfterRun = get_error_handler();
            restore_error_handler();
        }

        self::assertSame($previousHandler, $handlerAfterRun);
    }

    /**
     * @param Closure(ContainerBuilder): void $configureContainer
     *
     * @return list<string>
     */
    private function buildContainerAndCollectErrors(
        Closure $configureContainer,
        DeprecationScope $scope = DeprecationScope::Ibexa
    ): array {
        $container = new ContainerBuilder();
        $configureContainer($container);

        $messages = [];
        set_error_handler(static function (
            int $type,
            string $message
        ) use (&$messages): bool {
            $messages[] = $message;

            return true;
        });

        try {
            (new ContainerBuildDeprecationFilter(self::FIXTURES_VENDOR_DIR, $scope))->run(static function () use ($container): void {
                $container->compile();
            });
        } finally {
            restore_error_handler();
        }

        return $messages;
    }

    private static function registerServiceReferencingDeprecatedAlias(
        ContainerBuilder $container,
        string $serviceId,
        string $serviceClass
    ): void {
        $container->register('acme.event_dispatcher', stdClass::class);
        $container
            ->setAlias('acme.deprecated_event_dispatcher', 'acme.event_dispatcher')
            ->setDeprecated('acme/package', '1.0', 'The "%alias_id%" alias is deprecated.');
        $container
            ->register($serviceId, $serviceClass)
            ->setPublic(true)
            ->addArgument(new Reference('acme.deprecated_event_dispatcher'));
    }

    private static function createDeprecatingPass(): CompilerPassInterface
    {
        return new class() implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                trigger_deprecation('ibexa/test-core', '6.0', 'First-party compiler pass deprecation.');
            }
        };
    }

    private static function createFunctionCallingPass(string $functionFixture): CompilerPassInterface
    {
        return new class(self::requireFunction($functionFixture)) implements CompilerPassInterface {
            public function __construct(
                private readonly Closure $function
            ) {}

            public function process(ContainerBuilder $container): void
            {
                ($this->function)();
            }
        };
    }

    private static function createThirdPartyFunctionCallingPass(string $functionFixture): CompilerPassInterface
    {
        $createPass = require self::FIXTURES_DIR . '/vendor/acme/function_calling_pass.php';
        assert($createPass instanceof Closure);

        $pass = $createPass(self::requireFunction($functionFixture));
        assert($pass instanceof CompilerPassInterface);

        return $pass;
    }

    private static function requireCompilerPass(string $fixture): CompilerPassInterface
    {
        $pass = require self::FIXTURES_DIR . '/' . $fixture;
        assert($pass instanceof CompilerPassInterface);

        return $pass;
    }

    private static function requireFunction(string $fixture): Closure
    {
        $function = require self::FIXTURES_DIR . '/' . $fixture;
        assert($function instanceof Closure);

        return $function;
    }
}
