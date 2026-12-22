<?php

declare(strict_types=1);

namespace Flawe\FlareBundle\Tests\Support;

use Flawe\FlareBundle\FlareBundle;
use PHPUnit\Framework\TestCase;
use Spatie\FlareClient\Flare;
use Spatie\FlareClient\Senders\Sender;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Component\EventDispatcher\EventDispatcher;

abstract class BundleTestCase extends TestCase
{
    /**
     * @param array<string, mixed> $config
     *
     * @return array{bundle: FlareBundle, container: ContainerBuilder, sender: RecordingSender}
     */
    protected function createBundle(array $config): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());

        $bundle    = new FlareBundle();
        $extension = $bundle->getContainerExtension();

        if (!$extension instanceof ExtensionInterface) {
            throw new \LogicException('The Flare bundle extension is not available.');
        }

        $bundle->build($container);
        $extension->load([$config], $container);

        $container->setDefinition(
            Sender::class,
            (new Definition(RecordingSender::class))->setPublic(true),
        );
        $container->setDefinition(
            'event_dispatcher',
            (new Definition(EventDispatcher::class))->setPublic(true),
        );
        $container->addCompilerPass(new RegisterListenersPass());
        $container->compile();

        $sender = $container->get(Sender::class);

        if (!$sender instanceof RecordingSender) {
            throw new \LogicException('The recording sender is not available.');
        }

        return [
            'bundle'    => $bundle,
            'container' => $container,
            'sender'    => $sender,
        ];
    }

    protected function getFlare(ContainerBuilder $container): Flare
    {
        $flare = $container->get('flare');

        if (!$flare instanceof Flare) {
            throw new \LogicException('The public flare service is not available.');
        }

        return $flare;
    }
}
