<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils;

use Elkuku\SymfonyUtils\Controller\AboutController;
use Elkuku\SymfonyUtils\Controller\LogviewController;
use Elkuku\SymfonyUtils\Controller\SystemInfoController;
use Elkuku\SymfonyUtils\DataCollector\GitDataCollector;
use Elkuku\SymfonyUtils\Git\GitInfo;
use Elkuku\SymfonyUtils\Service\AboutInfo;
use Elkuku\SymfonyUtils\Service\DeployLogParser;
use Elkuku\SymfonyUtils\Service\SystemInfo;
use Elkuku\SymfonyUtils\Twig\GitExtension;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

class ElkukuSymfonyUtilsBundle extends AbstractBundle
{
    public string $extensionAlias = 'elkuku_symfony_utils';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->booleanNode('expose_sf_version')->defaultFalse()->end()
                ->booleanNode('expose_php_version')->defaultFalse()->end()
                ->booleanNode('expose_db_version')
                    ->info('Adds db_platform and db_version to /system/info/. Needs Doctrine DBAL.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('expose_last_deploy')
                    ->info('Adds last_deploy (time and status of the newest run in admin.deploy_log) to /system/info/.')
                    ->defaultFalse()
                ->end()
                ->arrayNode('admin')
                    ->addDefaultsIfNotSet()
                    ->info('The About and deploy log pages. They need symfony/twig-bundle and symfony/security-bundle.')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('role')
                            ->info('The role a user needs to see the pages.')
                            ->defaultValue('ROLE_ADMIN')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('base_template')
                            ->info('The template the pages extend. It needs a "title" and a "body" block.')
                            ->defaultValue('base.html.twig')
                            ->cannotBeEmpty()
                        ->end()
                        ->scalarNode('deploy_log')
                            ->info('The log file bin/deploy writes to.')
                            ->defaultValue('%kernel.project_dir%/var/log/deploy.log')
                            ->cannotBeEmpty()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    /**
     * @param array{
     *     expose_sf_version: bool,
     *     expose_php_version: bool,
     *     expose_db_version: bool,
     *     expose_last_deploy: bool,
     *     admin: array{enabled: bool, role: string, base_template: string, deploy_log: string},
     * } $config the processed configuration, see configure()
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        $services
            ->set('elkuku_symfony_utils.deploy_log_parser', DeployLogParser::class)
            ->alias(DeployLogParser::class, 'elkuku_symfony_utils.deploy_log_parser');

        $services
            ->set('elkuku_symfony_utils.system_info', SystemInfo::class)
            ->args([
                $config['expose_sf_version'],
                $config['expose_php_version'],
                $config['expose_db_version'],
                $config['expose_last_deploy'],
                // Optional: projects without Doctrine report no database.
                $config['expose_db_version'] ? service('doctrine.dbal.default_connection')->nullOnInvalid() : null,
                service('elkuku_symfony_utils.deploy_log_parser'),
                $config['admin']['deploy_log'],
                '%kernel.project_dir%',
            ])
            ->alias(SystemInfo::class, 'elkuku_symfony_utils.system_info');

        $services
            ->set('elkuku_symfony_utils.system_info_controller', SystemInfoController::class)
            ->args([service('elkuku_symfony_utils.system_info')])
            ->tag('controller.service_arguments');

        $this->loadGit($services, $builder);

        if (!$config['admin']['enabled']) {
            return;
        }

        $admin = $config['admin'];

        $services
            ->set('elkuku_symfony_utils.about_info', AboutInfo::class)
            ->args([
                service('kernel'),
                // Optional: projects without Doctrine get no database section.
                service('doctrine.dbal.default_connection')->nullOnInvalid(),
            ]);

        $services
            ->set('elkuku_symfony_utils.about_controller', AboutController::class)
            ->args([
                service('kernel'),
                service('twig'),
                service('security.authorization_checker'),
                $admin['role'],
                $admin['base_template'],
                service('elkuku_symfony_utils.about_info'),
            ])
            ->tag('controller.service_arguments');

        $services
            ->set('elkuku_symfony_utils.logview_controller', LogviewController::class)
            ->args([
                service('elkuku_symfony_utils.deploy_log_parser'),
                service('twig'),
                service('security.authorization_checker'),
                $admin['role'],
                $admin['base_template'],
                $admin['deploy_log'],
            ])
            ->tag('controller.service_arguments');
    }

    /**
     * The deployed commit for templates (git_commit()) and the Git panel of the profiler toolbar.
     */
    private function loadGit(ServicesConfigurator $services, ContainerBuilder $builder): void
    {
        $services
            ->set('elkuku_symfony_utils.git_info', GitInfo::class)
            ->args(['%kernel.project_dir%'])
            ->alias(GitInfo::class, 'elkuku_symfony_utils.git_info');

        // The extension is loaded in a container of its own, so ask the kernel which bundles are there.
        $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];
        $bundles = \is_array($bundles) ? $bundles : [];

        if (isset($bundles['TwigBundle'])) {
            $services
                ->set('elkuku_symfony_utils.twig.git', GitExtension::class)
                ->args([service('elkuku_symfony_utils.git_info')])
                ->tag('twig.extension');
        }

        if (isset($bundles['WebProfilerBundle'])) {
            $services
                ->set('elkuku_symfony_utils.data_collector.git', GitDataCollector::class)
                ->args([service('elkuku_symfony_utils.git_info')])
                ->tag('data_collector', [
                    'id' => GitDataCollector::NAME,
                    'template' => '@ElkukuSymfonyUtils/data_collector/git.html.twig',
                ]);
        }
    }
}
