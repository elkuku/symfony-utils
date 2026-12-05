<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/maintenance.php in a front controller, bin/maintenance and the maintenance steps of bin/deploy.
 */
class MaintenanceTest extends TestCase
{
    use ScriptProjectTrait;

    private const string INDEX_PHP = <<<'PHP'
        <?php
        register_shutdown_function(static function (): void { echo "\nstatus=".var_export(http_response_code(), true); });
        require dirname(__DIR__).'/bin/maintenance.php';
        echo 'app';

        PHP;

    public function testFrontControllerRunsTheAppWithoutLockFile(): void
    {
        $project = $this->createWebProject();

        $output = $this->request($project, '203.0.113.7');

        self::assertStringStartsWith('app', $output);
    }

    public function testFrontControllerServesTheBuiltInPage(): void
    {
        $project = $this->createWebProject();
        $this->runCommand(\escapeshellarg($project.'/bin/maintenance').' on');

        $output = $this->request($project, '203.0.113.7');

        self::assertStringContainsString('<h1>Down for maintenance</h1>', $output);
        self::assertStringNotContainsString('app', \substr($output, -20));
        self::assertStringEndsWith('status=503', $output);
    }

    public function testFrontControllerServesTheProjectPage(): void
    {
        $project = $this->createWebProject();
        \mkdir($project.'/templates');
        \file_put_contents($project.'/templates/maintenance.html', '<p>Custom page</p>');
        $this->runCommand(\escapeshellarg($project.'/bin/maintenance').' on');

        $output = $this->request($project, '203.0.113.7');

        self::assertStringStartsWith('<p>Custom page</p>', $output);
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function allowedIps(): array
    {
        return [
            'same IPv4' => ['203.0.113.7', '203.0.113.7', true],
            'other IPv4' => ['203.0.113.8', '203.0.113.7', false],
            'IPv4 in range' => ['192.168.17.4', '192.168.0.0/16', true],
            'IPv4 outside range' => ['192.169.0.1', '192.168.0.0/16', false],
            'IPv4 in odd range' => ['10.0.0.130', '10.0.0.128/25', true],
            'IPv4 outside odd range' => ['10.0.0.127', '10.0.0.128/25', false],
            'everything' => ['8.8.8.8', '0.0.0.0/0', true],
            'same IPv6' => ['2001:db8::1', '2001:db8::1', true],
            'IPv6 in range' => ['2001:db8:abcd::1', '2001:db8::/32', true],
            'IPv6 outside range' => ['2001:db9::1', '2001:db8::/32', false],
            'IPv4 against IPv6 range' => ['203.0.113.7', '::/0', false],
            'prefix too long' => ['203.0.113.7', '203.0.113.7/33', false],
        ];
    }

    #[DataProvider('allowedIps')]
    public function testFrontControllerLetsAllowedIpsThrough(string $clientIp, string $allowed, bool $passes): void
    {
        $project = $this->createWebProject();
        $this->runCommand(\escapeshellarg($project.'/bin/maintenance').' on 198.51.100.1 '.\escapeshellarg($allowed));

        $output = $this->request($project, $clientIp);

        if ($passes) {
            self::assertStringStartsWith('app', $output);
        } else {
            self::assertStringEndsWith('status=503', $output);
        }
    }

    public function testFrontControllerIgnoresInvalidLines(): void
    {
        $project = $this->createWebProject();
        \mkdir($project.'/var');
        \file_put_contents($project.'/var/maintenance.lock', "# 203.0.113.7\nnonsense\n203.0.113.7/abc\n\n");

        self::assertStringEndsWith('status=503', $this->request($project, '203.0.113.7'));
        self::assertStringEndsWith('status=503', $this->request($project, null));
    }

    public function testOnStatusOff(): void
    {
        $project = $this->createWebProject();
        $maintenance = \escapeshellarg($project.'/bin/maintenance');

        self::assertSame('Maintenance mode is off.', $this->runCommand($maintenance));

        $output = $this->runCommand($maintenance.' on 203.0.113.7 2001:db8::/32');
        self::assertSame("Maintenance mode is on.\nAllowed: 203.0.113.7 2001:db8::/32", $output);
        self::assertSame("Maintenance mode is on.\nAllowed: 203.0.113.7 2001:db8::/32", $this->runCommand($maintenance.' status'));

        $this->runCommand($maintenance.' on');
        self::assertSame('Maintenance mode is on.', $this->runCommand($maintenance.' status'));

        self::assertSame('Maintenance mode is off.', $this->runCommand($maintenance.' off'));
        self::assertFileDoesNotExist($project.'/var/maintenance.lock');
        self::assertSame('Maintenance mode is off.', $this->runCommand($maintenance.' off'));
    }

    public function testOnRejectsInvalidAddresses(): void
    {
        $project = $this->createWebProject();

        $output = $this->runCommand(\escapeshellarg($project.'/bin/maintenance').' on 203.0.113.7 "evil; rm"', 1);

        self::assertStringContainsString('is not an IP address or a CIDR range', $output);
        self::assertFileDoesNotExist($project.'/var/maintenance.lock');
    }

    public function testOnWarnsWhenTheFrontControllerIsNotWired(): void
    {
        $project = $this->createProject('maintenance');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/maintenance').' on');

        self::assertStringContainsString("WARNING: public/index.php doesn't require bin/maintenance.php", $output);
    }

    public function testUnknownAction(): void
    {
        $project = $this->createProject('maintenance');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/maintenance').' maybe', 1);

        self::assertStringContainsString('Usage: bin/maintenance', $output);
    }

    public function testDeployTurnsMaintenanceModeOnAndOff(): void
    {
        $project = $this->createDeployProject();
        $this->wireFrontController($project);
        $this->createHook($project, 'pre', 'test -f var/maintenance.lock && echo pre-on >> hooks.log');
        $this->createHook($project, 'post', 'test -f var/maintenance.lock && echo post-on >> hooks.log');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertStringEqualsFile($project.'/hooks.log', "pre-on\npost-on\n", $output);
        self::assertFileDoesNotExist($project.'/var/maintenance.lock', $output);
    }

    public function testDeploySkipsMaintenanceModeWhenTheFrontControllerIsNotWired(): void
    {
        $project = $this->createDeployProject();
        $this->createHook($project, 'pre', 'test -f var/maintenance.lock && touch pre-on; true');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertStringNotContainsString('maintenance', $output);
        self::assertFileDoesNotExist($project.'/pre-on');
    }

    public function testDeployLeavesManualMaintenanceModeOn(): void
    {
        $project = $this->createDeployProject();
        $this->wireFrontController($project);
        $this->runCommand(\escapeshellarg($project.'/bin/maintenance').' on 203.0.113.7');
        $lock = (string) \file_get_contents($project.'/var/maintenance.lock');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));

        self::assertStringContainsString('stays on', $output);
        self::assertStringEqualsFile($project.'/var/maintenance.lock', $lock);
    }

    public function testDeployKeepsMaintenanceModeOnWhenAStepFails(): void
    {
        $project = $this->createDeployProject();
        $this->wireFrontController($project);
        $this->createHook($project, 'post', 'exit 3');

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'), 1);
        self::assertFileExists($project.'/var/maintenance.lock', $output);

        // The next deploy recognizes its own lock file and turns maintenance mode off.
        \unlink($project.'/bin/deploy.post');
        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'));
        self::assertFileDoesNotExist($project.'/var/maintenance.lock', $output);
    }

    public function testDeployKeepsMaintenanceModeOnWhenTheAppDoesNotBoot(): void
    {
        $project = $this->createDeployProject();
        $this->wireFrontController($project);
        $php = $project.'/fake-php';
        \file_put_contents($php, "#!/bin/bash\n[ \"\$1 \$2\" != 'bin/console about' ]\n");
        \chmod($php, 0o755);
        \file_put_contents($project.'/bin/deploy.env', 'PHP_BIN='.\escapeshellarg($php)."\n", \FILE_APPEND);

        $output = $this->runCommand(\escapeshellarg($project.'/bin/deploy'), 1);

        self::assertStringContainsString("ERROR: The application doesn't boot. Maintenance mode stays on.", $output);
        self::assertFileExists($project.'/var/maintenance.lock');
    }

    private function createWebProject(): string
    {
        $project = $this->createProject('maintenance', 'maintenance.php');
        $this->wireFrontController($project);

        return $project;
    }

    private function wireFrontController(string $project): void
    {
        \mkdir($project.'/public');
        \file_put_contents($project.'/public/index.php', self::INDEX_PHP);
    }

    /**
     * Runs public/index.php like a web request from the given client address.
     */
    private function request(string $project, ?string $clientIp): string
    {
        $env = null === $clientIp ? 'env -u REMOTE_ADDR' : 'env REMOTE_ADDR='.\escapeshellarg($clientIp);

        return $this->runCommand($env.' '.\escapeshellarg(\PHP_BINARY).' '.\escapeshellarg($project.'/public/index.php'));
    }
}
