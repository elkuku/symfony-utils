<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Tests;

/**
 * Temporary project folders with copies of the resources/bin scripts.
 */
trait ScriptProjectTrait
{
    private const string BIN_DIR = __DIR__.'/../resources/bin';

    /** @var list<string> */
    private array $tempDirs = [];

    private function createHook(string $project, string $name, string $command): void
    {
        $hook = $project.'/bin/deploy.'.$name;
        \file_put_contents($hook, "#!/bin/bash\n".$command."\n");
        \chmod($hook, 0o755);
    }

    /**
     * A project folder with the given scripts in bin/.
     */
    private function createProject(string ...$scripts): string
    {
        $project = \sys_get_temp_dir().'/symfony-utils-'.\bin2hex(\random_bytes(4));
        \mkdir($project.'/bin', 0o777, true);
        $this->tempDirs[] = $project;

        foreach ($scripts as $script) {
            \copy(self::BIN_DIR.'/'.$script, $project.'/bin/'.$script);
            \chmod($project.'/bin/'.$script, \fileperms(self::BIN_DIR.'/'.$script) & 0o777);
        }

        return $project;
    }

    /**
     * A project folder with bin/deploy, where "true" stands in for PHP and Composer.
     */
    private function createDeployProject(): string
    {
        $project = $this->createProject('deploy', 'maintenance', 'maintenance.php');
        \mkdir($project.'/work');
        \file_put_contents($project.'/bin/deploy.env', "PHP_BIN=true\nCOMPOSER_BIN=true\n");

        return $project;
    }

    private function runCommand(string $command, int $expectedExitCode = 0): string
    {
        \exec($command.' 2>&1', $output, $exitCode);
        $text = \implode("\n", $output);
        self::assertSame($expectedExitCode, $exitCode, $command."\n".$text);

        return $text;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            \exec('rm -rf '.\escapeshellarg($dir));
        }
    }
}
