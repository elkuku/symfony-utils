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
    use ScriptProjectTrait;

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
            'maintenance' => ['maintenance', true],
            'functions.sh' => ['functions.sh', false],
            'maintenance.php' => ['maintenance.php', false],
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
        $lint = \str_ends_with($script, '.php') ? \escapeshellarg(\PHP_BINARY).' -l ' : 'bash -n ';
        \exec($lint.\escapeshellarg(self::BIN_DIR.'/'.$script).' 2>&1', $output, $exitCode);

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

    public function testDeployRunsTheHooksInOrder(): void
    {
        $project = $this->createDeployProject();
        $this->createHook($project, 'pre', 'echo "pre $APP_ENV $PHP_BIN $COMPOSER_BIN" >> hooks.log');
        $this->createHook($project, 'pre-migrate', 'echo "pre-migrate $APP_ENV $PHP_BIN $COMPOSER_BIN" >> hooks.log');
        $this->createHook($project, 'post', 'echo "post $APP_ENV" >> hooks.log');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertStringEqualsFile(
            $project.'/hooks.log',
            "pre prod true true\npre-migrate prod true true\npost prod\n",
            $output,
        );
        self::assertLessThan(
            \strpos($output, 'Installing composer dependencies'),
            \strpos($output, 'Running bin/deploy.pre ...'),
        );
        self::assertGreaterThan(
            \strpos($output, 'Compiling assets'),
            \strpos($output, 'Running bin/deploy.pre-migrate'),
        );
        self::assertLessThan(
            \strpos($output, 'Executing db migrations'),
            \strpos($output, 'Running bin/deploy.pre-migrate'),
        );
        self::assertGreaterThan(
            \strpos($output, 'Executing db migrations'),
            \strpos($output, 'Running bin/deploy.post'),
        );
    }

    public function testDeployStopsWhenThePreHookFails(): void
    {
        $project = $this->createDeployProject();
        $this->createHook($project, 'pre', 'exit 3');
        $this->createHook($project, 'post', 'touch post-ran');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'), 1);

        self::assertStringContainsString('ERROR: bin/deploy.pre failed.', $output);
        self::assertStringNotContainsString('Installing composer dependencies', $output);
        self::assertFileDoesNotExist($project.'/post-ran');
    }

    public function testDeployStopsBeforeTheMigrationsWhenThePreMigrateHookFails(): void
    {
        $project = $this->createDeployProject();
        $this->createHook($project, 'pre-migrate', 'exit 3');
        $this->createHook($project, 'post', 'touch post-ran');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'), 1);

        self::assertStringContainsString('ERROR: bin/deploy.pre-migrate failed.', $output);
        self::assertStringNotContainsString('Executing db migrations', $output);
        self::assertFileDoesNotExist($project.'/post-ran');
    }

    public function testDeployFailsWhenThePostHookFails(): void
    {
        $project = $this->createDeployProject();
        $this->createHook($project, 'post', 'exit 3');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'), 1);

        self::assertStringContainsString('ERROR: bin/deploy.post failed.', $output);
        self::assertStringNotContainsString('<<<===', $output);
    }

    public function testDeployStopsWhenAHookIsNotExecutable(): void
    {
        $project = $this->createDeployProject();
        $this->createHook($project, 'pre', 'true');
        \chmod($project.'/bin/deploy.pre', 0o644);

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'), 1);

        self::assertStringContainsString('ERROR: bin/deploy.pre is not executable.', $output);
    }

    public function testDeployRemovesTheProdCacheAfterThePreHook(): void
    {
        $project = $this->createDeployProject();
        \mkdir($project.'/var/cache/prod/Container', 0o777, true);
        \touch($project.'/var/cache/prod/Container/old.php');
        // A pre hook that uses the console builds a cache from the old code.
        $this->createHook($project, 'pre', 'touch var/cache/prod/from-pre-hook');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertDirectoryDoesNotExist($project.'/var/cache/prod', $output);
        self::assertSame([], \glob($project.'/var/cache/prod.old-*'), $output);
        self::assertGreaterThan(
            \strpos($output, 'Running bin/deploy.pre ...'),
            \strpos($output, 'Removing the prod cache'),
        );
        self::assertLessThan(
            \strpos($output, 'Installing composer dependencies'),
            \strpos($output, 'Removing the prod cache'),
        );
    }

    public function testDeployRemovesOldCacheCopiesOfAFailedDeploy(): void
    {
        $project = $this->createDeployProject();
        \mkdir($project.'/var/cache/prod.old-123/Container', 0o777, true);

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertDirectoryDoesNotExist($project.'/var/cache/prod.old-123', $output);
        self::assertStringNotContainsString('Removing the prod cache', $output);
    }

    public function testDeployWithoutProdCacheSkipsTheStep(): void
    {
        $project = $this->createDeployProject();

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertStringNotContainsString('Removing the prod cache', $output);
        self::assertStringContainsString('<<<===', $output);
    }

    public function testDeployKeepsGoingWhenTheOldCacheCannotBeRemoved(): void
    {
        if (\function_exists('posix_geteuid') && 0 === \posix_geteuid()) {
            self::markTestSkipped('root can remove the read-only folder.');
        }

        $project = $this->createDeployProject();
        \mkdir($project.'/var/cache/prod/locked', 0o777, true);
        \touch($project.'/var/cache/prod/locked/file');
        \chmod($project.'/var/cache/prod/locked', 0o555);

        try {
            $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));
        } finally {
            \exec('chmod -R u+w '.\escapeshellarg($project.'/var/cache'));
        }

        self::assertDirectoryDoesNotExist($project.'/var/cache/prod', $output);
        self::assertMatchesRegularExpression('/WARNING: Could not remove var\/cache\/prod\.old-\d+\./', $output);
        self::assertStringContainsString('<<<===', $output);
    }
}
