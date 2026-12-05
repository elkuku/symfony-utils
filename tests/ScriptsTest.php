<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Flex recipe copies resources/bin/ into a project's bin/ folder and keeps the executable bit.
 */
class ScriptsTest extends TestCase
{
    private const string BIN_DIR = __DIR__.'/../resources/bin';

    /** @var list<string> */
    private array $tempDirs = [];

    /**
     * @return array<string, array{string, bool}>
     */
    public static function scripts(): array
    {
        return [
            'install' => ['install', true],
            'start' => ['start', true],
            'stop' => ['stop', true],
            'deploy' => ['deploy', true],
            'functions.sh' => ['functions.sh', false],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function scriptNames(): array
    {
        return \array_map(static fn (array $script): array => [$script[0]], self::scripts());
    }

    #[DataProvider('scripts')]
    public function testPermissions(string $script, bool $executable): void
    {
        self::assertFileExists(self::BIN_DIR.'/'.$script);
        self::assertSame($executable, \is_executable(self::BIN_DIR.'/'.$script));
    }

    #[DataProvider('scriptNames')]
    public function testSyntax(string $script): void
    {
        \exec('bash -n '.\escapeshellarg(self::BIN_DIR.'/'.$script).' 2>&1', $output, $exitCode);

        self::assertSame(0, $exitCode, \implode("\n", $output));
    }

    public function testNoOtherFiles(): void
    {
        $files = \array_values(\array_diff(\scandir(self::BIN_DIR) ?: [], ['.', '..']));
        \sort($files);

        $expected = \array_keys(self::scripts());
        \sort($expected);

        self::assertSame($expected, $files, 'Every file in resources/bin ends up in the projects\' bin/ folder.');
    }

    public function testDeployWritesTheCommitOfDeployGitDirToShaTxt(): void
    {
        $project = $this->createDeployProject();
        $gitDir = $project.'/source.git';
        $this->runCommand('git init -q --bare '.\escapeshellarg($gitDir));
        $this->runCommand(\sprintf(
            'git -C %1$s init -q && git -C %1$s -c user.name=t -c user.email=t@example.com -c commit.gpgsign=false commit -q --allow-empty -m init && git -C %1$s push -q %2$s HEAD:refs/heads/master && git --git-dir=%2$s symbolic-ref HEAD refs/heads/master',
            \escapeshellarg($project.'/work'),
            \escapeshellarg($gitDir),
        ));
        $sha = \trim($this->runCommand('git --git-dir='.\escapeshellarg($gitDir).' rev-parse HEAD'));
        \file_put_contents($project.'/bin/deploy.env', 'DEPLOY_GIT_DIR='.\escapeshellarg($gitDir)."\n", \FILE_APPEND);

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertStringEqualsFile($project.'/sha.txt', $sha."\n", $output);
    }

    public function testDeployWithoutDeployGitDirWritesNoShaTxt(): void
    {
        $project = $this->createDeployProject();

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertFileDoesNotExist($project.'/sha.txt', $output);
    }

    public function testDeployKeepsGoingWhenDeployGitDirIsNoRepository(): void
    {
        $project = $this->createDeployProject();
        \file_put_contents($project.'/bin/deploy.env', 'DEPLOY_GIT_DIR='.\escapeshellarg($project.'/missing.git')."\n", \FILE_APPEND);

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertFileDoesNotExist($project.'/sha.txt', $output);
        self::assertStringContainsString('WARNING: Could not read the commit', $output);
        self::assertStringContainsString('<<<===', $output);
    }

    /**
     * A project folder with bin/deploy, where "true" stands in for PHP and Composer.
     */
    private function createDeployProject(): string
    {
        $project = \sys_get_temp_dir().'/symfony-utils-deploy-'.\bin2hex(\random_bytes(4));
        \mkdir($project.'/bin', 0o777, true);
        \mkdir($project.'/work');
        \copy(self::BIN_DIR.'/deploy', $project.'/bin/deploy');
        \chmod($project.'/bin/deploy', 0o755);
        \file_put_contents($project.'/bin/deploy.env', "PHP_BIN=true\nCOMPOSER_BIN=true\n");
        $this->tempDirs[] = $project;

        return $project;
    }

    private function runCommand(string $command): string
    {
        \exec($command.' 2>&1', $output, $exitCode);
        $text = \implode("\n", $output);
        self::assertSame(0, $exitCode, $command."\n".$text);

        return $text;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            \exec('rm -rf '.\escapeshellarg($dir));
        }
    }
}
