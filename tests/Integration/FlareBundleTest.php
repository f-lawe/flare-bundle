<?php

declare(strict_types=1);

namespace Flawe\FlareBundle\Tests\Integration;

use Flawe\FlareBundle\Tests\Support\BundleTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Spatie\FlareClient\Flare;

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
}
