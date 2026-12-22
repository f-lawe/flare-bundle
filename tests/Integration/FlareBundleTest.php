<?php

declare(strict_types=1);

namespace Flawe\FlareBundle\Tests\Integration;

use Flawe\FlareBundle\FlareBundle;
use Flawe\FlareBundle\Logger;
use Flawe\FlareBundle\Tests\Support\BundleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\NullLogger;
use Spatie\FlareClient\Flare;
use Spatie\FlareClient\Reporter;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\ErrorHandler\ErrorHandler;

/**
 * @internal
 */
final class FlareBundleTest extends BundleTestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDefaultConfigurationExposesPublicFlareService(): void
    {
        ['container' => $container] = $this->createBundle([]);

        self::assertTrue($container->has('flare'));
        self::assertInstanceOf(Flare::class, $this->getFlare($container));
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('provideMissingOrEmptyKeyDisablesFlareCases')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMissingOrEmptyKeyDisablesFlare(array $config): void
    {
        ['container' => $container, 'sender' => $sender] = $this->createBundle(
            array_merge(['use_defaults' => false], $config),
        );

        $flare = $this->getFlare($container);

        self::assertNull($flare->report(new \RuntimeException('Disabled report')));
        $flare->log()->record('Disabled log');
        self::assertSame([], $sender->requests());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function provideMissingOrEmptyKeyDisablesFlareCases(): iterable
    {
        yield 'missing key' => [[]];

        yield 'empty key' => [['key' => '']];

        yield 'whitespace key' => [['key' => '   ']];
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLoggerIsDecoratedWithoutMonolog(): void
    {
        ['container' => $container] = $this->createBundle([
            'key'          => 'test-key',
            'use_defaults' => false,
            'log'          => ['enable' => true],
        ], loggerClass: NullLogger::class);

        $logger = $container->get('logger');
        self::assertInstanceOf(Logger::class, $logger);

        $logger->info('Decorated');

        $logs = $this->getFlare($container)->log()->logs();
        self::assertCount(1, $logs);
        self::assertSame('Decorated', $logs[0]['body']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testAutoRegisterFalseKeepsOriginalLoggerWithoutMonolog(): void
    {
        ['container' => $container] = $this->createBundle([
            'key'          => 'test-key',
            'use_defaults' => false,
            'log'          => [
                'enable'        => true,
                'auto_register' => false,
            ],
        ], loggerClass: NullLogger::class);

        $logger = $container->get('logger');
        self::assertInstanceOf(NullLogger::class, $logger);
        self::assertFalse($container->hasDefinition(Logger::class));

        $logger->info('Not sent to Flare');

        self::assertSame([], $this->getFlare($container)->log()->logs());
    }

    public function testPrependExtensionReturnsEarlyWithoutMonolog(): void
    {
        $bundle    = new FlareBundle();
        $extension = $bundle->getContainerExtension();

        self::assertInstanceOf(ExtensionInterface::class, $extension);
        self::assertInstanceOf(PrependExtensionInterface::class, $extension);

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $container->registerExtension($extension);
        $extension->prepend($container);

        self::assertFalse($container->hasExtension('monolog'));
        self::assertSame([], $container->getExtensionConfig('monolog'));
    }

    public function testBootReturnsEarlyWithoutContainer(): void
    {
        $bundle = new FlareBundle();
        $bundle->setContainer(null);
        $bundle->boot();

        self::assertInstanceOf(FlareBundle::class, $bundle);
    }

    public function testBootReturnsEarlyWithInvalidFlareService(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition('flare', (new Definition(\stdClass::class))->setPublic(true));
        $container->compile();

        $flare  = $container->get('flare');
        $bundle = new FlareBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        self::assertSame($flare, $container->get('flare'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBootUsesTraceparentFromServer(): void
    {
        $traceparent                 = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $_SERVER['HTTP_TRACEPARENT'] = $traceparent;

        try {
            ['bundle' => $bundle, 'container' => $container] = $this->createBundle([
                'key'          => 'test-key',
                'use_defaults' => false,
                'sampling'     => ['strategy' => 'always'],
                'subtasks'     => 'never',
            ]);

            $bundle->setContainer($container);
            $bundle->boot();

            self::assertSame(
                '4bf92f3577b34da6a3ce929d0e0e4736',
                $this->getFlare($container)->tracer->currentTraceId(),
            );
        }
        finally {
            unset($_SERVER['HTTP_TRACEPARENT']);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBootRegistersExceptionHandlerWithoutSymfonyErrorHandler(): void
    {
        ['bundle' => $bundle, 'container' => $container] = $this->createBundle([
            'key'          => 'test-key',
            'use_defaults' => false,
            'sampling'     => ['strategy' => 'never'],
            'subtasks'     => 'never',
        ]);

        $bundle->setContainer($container);
        $bundle->boot();

        $handler = set_exception_handler(null);
        restore_exception_handler();

        self::assertIsArray($handler);
        self::assertInstanceOf(Reporter::class, $handler[0]);
        self::assertSame('handleException', $handler[1]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBootKeepsSymfonyExceptionHandler(): void
    {
        $errorHandler = new ErrorHandler();
        set_exception_handler([$errorHandler, 'handleException']);

        try {
            ['bundle' => $bundle, 'container' => $container] = $this->createBundle([
                'key'          => 'test-key',
                'use_defaults' => false,
                'sampling'     => ['strategy' => 'never'],
                'subtasks'     => 'never',
            ]);

            $bundle->setContainer($container);
            $bundle->boot();

            $handler = set_exception_handler(null);
            restore_exception_handler();

            self::assertIsArray($handler);
            self::assertSame($errorHandler, $handler[0]);
            self::assertSame('handleException', $handler[1]);
        }
        finally {
            restore_exception_handler();
        }
    }
}
