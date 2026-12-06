<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Tests;

use Elkuku\SymfonyUtils\ElkukuSymfonyUtilsBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;

class BundleTest extends TestCase
{
    public function testTheAdminPagesAreOffByDefault(): void
    {
        $extension = new ElkukuSymfonyUtilsBundle()->getContainerExtension();
        self::assertInstanceOf(ExtensionInterface::class, $extension);

        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', \sys_get_temp_dir());

        $extension->load([[]], $container);

        self::assertTrue($container->hasDefinition('elkuku_symfony_utils.system_info_controller'));
        self::assertFalse($container->hasDefinition('elkuku_symfony_utils.logview_controller'));
        self::assertFalse($container->hasDefinition('elkuku_symfony_utils.about_controller'));
    }
}
