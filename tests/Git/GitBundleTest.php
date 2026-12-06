<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Tests\Git;

use Elkuku\SymfonyUtils\DataCollector\GitDataCollector;
use Elkuku\SymfonyUtils\ElkukuSymfonyUtilsBundle;
use Elkuku\SymfonyUtils\Git\GitInfo;
use Elkuku\SymfonyUtils\Twig\GitExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Bundle\WebProfilerBundle\WebProfilerBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ExtensionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Source;

class GitBundleTest extends TestCase
{
    private const string SHA = '0f24f42e1234567890abcdef1234567890abcdef';

    /**
     * @return array<string, array{array<string, class-string>, bool, bool}>
     */
    public static function installedBundles(): array
    {
        return [
            'framework only' => [['FrameworkBundle' => FrameworkBundle::class], false, false],
            'with Twig' => [['TwigBundle' => TwigBundle::class], true, false],
            'with Twig and the profiler' => [
                ['TwigBundle' => TwigBundle::class, 'WebProfilerBundle' => WebProfilerBundle::class],
                true,
                true,
            ],
        ];
    }

    /**
     * @param array<string, class-string> $bundles
     */
    #[DataProvider('installedBundles')]
    public function testRegistersWhatTheInstalledBundlesSupport(array $bundles, bool $twig, bool $collector): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', \sys_get_temp_dir());
        $container->setParameter('kernel.bundles', $bundles);

        $extension = new ElkukuSymfonyUtilsBundle()->getContainerExtension();
        self::assertInstanceOf(ExtensionInterface::class, $extension);
        $extension->load([[]], $container);

        self::assertTrue($container->hasDefinition('elkuku_symfony_utils.git_info'));
        self::assertTrue($container->hasAlias(GitInfo::class));
        self::assertSame($twig, $container->hasDefinition('elkuku_symfony_utils.twig.git'));
        self::assertSame($collector, $container->hasDefinition('elkuku_symfony_utils.data_collector.git'));

        if ($collector) {
            self::assertSame(
                [['id' => GitDataCollector::NAME, 'template' => '@ElkukuSymfonyUtils/data_collector/git.html.twig']],
                $container->getDefinition('elkuku_symfony_utils.data_collector.git')->getTag('data_collector'),
            );
        }
    }

    public function testTwigFunction(): void
    {
        $dir = \sys_get_temp_dir().'/symfony-utils-twig-'.\bin2hex(\random_bytes(4));
        new Filesystem()->dumpFile($dir.'/sha.txt', self::SHA."\nJane Doe\n2026-12-06T11:39:42-05:00\nAdd <the> thing\n");

        try {
            $twig = new Environment(new ArrayLoader([
                'footer' => '{% if git_commit() %}v {{ git_commit()|slice(0, 7) }}{% else %}no version{% endif %}',
            ]));
            $twig->addExtension(new GitExtension(new GitInfo($dir)));
            self::assertSame('v 0f24f42', $twig->render('footer'));

            $twig = new Environment(new ArrayLoader([
                'footer' => '<span title="{{ git_commit_details().subject ?? \'\' }}">v {{ git_commit()|slice(0, 7) }}</span>',
            ]), ['autoescape' => 'html']);
            $twig->addExtension(new GitExtension(new GitInfo($dir)));
            self::assertSame('<span title="Add &lt;the&gt; thing">v 0f24f42</span>', $twig->render('footer'));

            $twig = new Environment(new ArrayLoader(['footer' => '{{ git_commit() ?? "no version" }}']));
            $twig->addExtension(new GitExtension(new GitInfo($dir.'/missing')));
            self::assertSame('no version', $twig->render('footer'));
        } finally {
            new Filesystem()->remove($dir);
        }
    }

    public function testDataCollector(): void
    {
        $dir = \sys_get_temp_dir().'/symfony-utils-collector-'.\bin2hex(\random_bytes(4));
        new Filesystem()->dumpFile($dir.'/.git/HEAD', "ref: refs/heads/main\n");
        new Filesystem()->dumpFile($dir.'/.git/refs/heads/main', self::SHA."\n");

        try {
            $collector = new GitDataCollector(new GitInfo($dir));
            $collector->collect(new Request(), new Response());

            self::assertSame(GitDataCollector::NAME, $collector->getName());
            self::assertSame('main', $collector->getBranch());
            self::assertSame(self::SHA, $collector->getCommit());

            $collector->reset();
            self::assertNull($collector->getBranch());
            self::assertNull($collector->getCommit());
            self::assertNull($collector->getLastCommit());
        } finally {
            new Filesystem()->remove($dir);
        }
    }

    public function testToolbarTemplateCompiles(): void
    {
        $twig = new Environment(new ArrayLoader());
        $source = new Source(
            (string) \file_get_contents(__DIR__.'/../../templates/data_collector/git.html.twig'),
            'git.html.twig',
        );

        // Parsing checks the syntax without loading the profiler's layout.
        $twig->parse($twig->tokenize($source));

        $this->addToAssertionCount(1);
    }
}
