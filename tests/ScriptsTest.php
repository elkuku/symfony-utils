<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Flex recipe copies resources/bin/ into a project's bin/ folder and keeps the executable bit.
 * The stubs there run the scripts in resources/scripts/ from the project's vendor folder.
 */
class ScriptsTest extends TestCase
{
    use ScriptProjectTrait;

    /**
     * @return array<string, array{string, bool}>
     */
    public static function binFiles(): array
    {
        return [
            'install' => ['install', true],
            'start' => ['start', true],
            'stop' => ['stop', true],
            'deploy' => ['deploy', true],
            'maintenance' => ['maintenance', true],
            'maintenance.php' => ['maintenance.php', false],
        ];
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function packageScripts(): array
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
     * @return array<string, array{string, bool}>
     */
    public static function allScripts(): array
    {
        $scripts = [];
        foreach (self::binFiles() as $name => [$file, $executable]) {
            $scripts['bin/'.$name] = [self::BIN_DIR.'/'.$file, $executable];
        }
        foreach (self::packageScripts() as $name => [$file, $executable]) {
            $scripts['scripts/'.$name] = [self::SCRIPTS_DIR.'/'.$file, $executable];
        }

        return $scripts;
    }

    #[DataProvider('allScripts')]
    public function testPermissions(string $path, bool $executable): void
    {
        self::assertFileExists($path);
        self::assertSame($executable, \is_executable($path));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allScriptPaths(): array
    {
        return \array_map(static fn (array $script): array => [$script[0]], self::allScripts());
    }

    #[DataProvider('allScriptPaths')]
    public function testSyntax(string $path): void
    {
        $lint = \str_ends_with($path, '.php') ? \escapeshellarg(\PHP_BINARY).' -l ' : 'bash -n ';
        \exec($lint.\escapeshellarg($path).' 2>&1', $output, $exitCode);

        self::assertSame(0, $exitCode, \implode("\n", $output));
    }

    public function testNoOtherFiles(): void
    {
        self::assertSame(
            self::sortedKeys(self::binFiles()),
            self::filesIn(self::BIN_DIR),
            'Every file in resources/bin ends up in the projects\' bin/ folder.',
        );
        self::assertSame(self::sortedKeys(self::packageScripts()), self::filesIn(self::SCRIPTS_DIR));
    }

    /**
     * @param array<string, mixed> $array
     *
     * @return list<string>
     */
    private static function sortedKeys(array $array): array
    {
        $keys = \array_keys($array);
        \sort($keys);

        return $keys;
    }

    /**
     * @return list<string>
     */
    private static function filesIn(string $dir): array
    {
        $files = \array_values(\array_diff(\scandir($dir) ?: [], ['.', '..']));
        \sort($files);

        return $files;
    }

    #[DataProvider('packageScriptNames')]
    public function testPackageScriptNeedsTheStub(string $script): void
    {
        $output = $this->runCommand('bash '.\escapeshellarg(self::SCRIPTS_DIR.'/'.$script), 1);

        self::assertStringContainsString('Run this script with bin/'.$script.' from the project.', $output);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function packageScriptNames(): array
    {
        return ['install' => ['install'], 'start' => ['start'], 'stop' => ['stop'], 'deploy' => ['deploy']];
    }

    #[DataProvider('devStubNames')]
    public function testDevStubFailsWithoutThePackage(string $script): void
    {
        $project = $this->createProject($script);

        $output = $this->runCommand(\escapeshellarg($project.'/bin/'.$script), 1);

        self::assertStringContainsString(self::PACKAGE_SCRIPTS.'/'.$script.' is missing. Run bin/install', $output);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function devStubNames(): array
    {
        return ['start' => ['start'], 'stop' => ['stop']];
    }

    public function testDevStubRunsThePackageScriptInTheProject(): void
    {
        $project = $this->createProject('stop');
        $this->installPackage($project);
        // A fake "symfony" command that logs where it runs.
        \mkdir($project.'/fakebin');
        \file_put_contents($project.'/fakebin/symfony', "#!/bin/bash\necho \"symfony \$* in \$PWD\" >> \"\$PWD/calls.log\"\n");
        \chmod($project.'/fakebin/symfony', 0o755);

        $output = $this->runCommand(
            'cd / && PATH='.\escapeshellarg($project.'/fakebin').':"$PATH" '.\escapeshellarg($project.'/bin/stop'),
        );

        self::assertStringEqualsFile($project.'/calls.log', 'symfony server:stop in '.$project."\n", $output);
    }

    public function testDeployRunsACopyOfThePackageScript(): void
    {
        $project = $this->createDeployProject();
        // Stands in for "composer install" replacing the package during the deploy.
        $this->createHook($project, 'pre', 'echo "echo NEW-VERSION-RAN" >> '.self::PACKAGE_SCRIPTS.'/deploy');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertStringNotContainsString('NEW-VERSION-RAN', $output);
        self::assertStringContainsString('<<<===', $output);
        self::assertSame([], \glob($project.'/var/deploy.*'), 'The copy is removed.');
    }

    public function testDeployReturnsTheExitCodeAndRemovesTheCopyWhenItFails(): void
    {
        $project = $this->createDeployProject();
        $this->createHook($project, 'pre', 'exit 3');

        $this->runCommand(\escapeshellarg($project.'/bin/deploy'), 1);

        self::assertSame([], \glob($project.'/var/deploy.*'));
    }

    public function testDeployInstallsTheDependenciesWhenThePackageIsMissing(): void
    {
        $project = $this->createDeployProject(withPackage: false);
        // A fake Composer that installs the package.
        \file_put_contents(
            $project.'/bin/deploy.env',
            'PHP_BIN=bash'."\n".'COMPOSER_BIN='.\escapeshellarg($project.'/fake-composer')."\n",
        );
        \file_put_contents(
            $project.'/fake-composer',
            "echo \"composer \$* \$APP_ENV\" >> composer.log\n"
            .'mkdir -p '.self::PACKAGE_SCRIPTS."\n"
            .'cp '.\escapeshellarg(self::SCRIPTS_DIR).'/* '.self::PACKAGE_SCRIPTS."/\n",
        );

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertStringContainsString('deploy is missing, installing composer dependencies', $output);
        self::assertStringStartsWith("composer install --no-dev --optimize-autoloader prod\n", (string) \file_get_contents($project.'/composer.log'), $output);
        self::assertStringContainsString('<<<===', $output);
    }

    public function testDeployFailsWhenComposerDoesNotInstallThePackage(): void
    {
        $project = $this->createDeployProject(withPackage: false);

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'), 1);

        self::assertStringContainsString('Is elkuku/symfony-utils in the "require" section of composer.json?', $output);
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

        $lines = \explode("\n", (string) \file_get_contents($project.'/sha.txt'));
        self::assertSame($sha, $lines[0], $output);
        self::assertSame('t', $lines[1]);
        self::assertNotFalse(\DateTimeImmutable::createFromFormat(\DATE_ATOM, $lines[2]));
        self::assertSame('init', $lines[3]);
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
