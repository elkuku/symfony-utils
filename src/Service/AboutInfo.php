<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Collects the facts shown on the About page, grouped in sections.
 *
 * A row is [label, value, state], where state is null or one of "ok", "warning", "danger"
 * and gives the value a colored badge.
 */
class AboutInfo
{
    public function __construct(
        private readonly KernelInterface $kernel,
        /** The Doctrine DBAL connection, or null if the project has none. */
        private readonly ?object $connection = null,
    ) {
    }

    /**
     * @return list<array{title: string, rows: list<array{0: string, 1: string, 2: ?string}>}>
     */
    public function sections(?Request $request = null, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();

        $sections = [
            ['title' => 'Symfony', 'rows' => $this->symfony($now)],
            ['title' => 'PHP', 'rows' => $this->php()],
        ];

        if (null !== $this->connection) {
            $sections[] = ['title' => 'Database', 'rows' => $this->database(new DatabaseConnection($this->connection))];
        }

        $sections[] = ['title' => 'Server', 'rows' => $this->server($request)];

        return $sections;
    }

    /**
     * @return list<array{0: string, 1: string, 2: ?string}>
     */
    private function symfony(\DateTimeImmutable $now): array
    {
        return [
            ['Version', Kernel::VERSION, null],
            ['Maintained until', Kernel::END_OF_MAINTENANCE, $this->lifecycleState(Kernel::END_OF_MAINTENANCE, $now)],
            ['End of life', Kernel::END_OF_LIFE, $this->lifecycleState(Kernel::END_OF_LIFE, $now)],
            ['Environment', $this->kernel->getEnvironment(), 'prod' === $this->kernel->getEnvironment() ? null : 'warning'],
            ['Debug', $this->kernel->isDebug() ? 'on' : 'off', $this->kernel->isDebug() ? 'warning' : null],
            ['Project directory', $this->kernel->getProjectDir(), null],
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: ?string}>
     */
    private function php(): array
    {
        $opcache = $this->opcache();

        return [
            ['Version', \PHP_VERSION, null],
            ['SAPI', \PHP_SAPI, null],
            ['Memory limit', (string) \ini_get('memory_limit'), null],
            ['Max execution time', \ini_get('max_execution_time').' s', null],
            ['Upload max size', (string) \ini_get('upload_max_filesize'), null],
            ['Time zone', \date_default_timezone_get(), null],
            ['OPcache', $opcache ? 'enabled' : 'disabled', $opcache ? 'ok' : null],
            ['intl', \extension_loaded('intl') ? 'ICU '.(\defined('INTL_ICU_VERSION') ? \INTL_ICU_VERSION : '?') : 'not loaded', null],
            ['Xdebug', \extension_loaded('xdebug') ? 'loaded' : 'not loaded', \extension_loaded('xdebug') ? 'warning' : null],
        ];
    }

    /**
     * @return list<array{0: string, 1: string, 2: ?string}>
     */
    private function database(DatabaseConnection $connection): array
    {
        try {
            $rows = [['Platform', $connection->platformName(), null]];
        } catch (\Throwable $throwable) {
            return [['Connection', 'failed: '.$throwable->getMessage(), 'danger']];
        }

        $actual = null;
        try {
            $actual = $connection->serverVersion();
            $rows[] = ['Server version', $actual, null];
        } catch (\Throwable $throwable) {
            $rows[] = ['Server version', 'unknown: '.$throwable->getMessage(), 'danger'];
        }

        $configured = $connection->configuredServerVersion();
        if (null !== $configured) {
            $rows[] = $this->configuredVersionRow($configured, $actual);
        }

        $rows[] = ['Database', $connection->databaseName() ?? '?', null];
        $rows[] = ['Driver', $connection->driver() ?? '?', null];

        $charset = $connection->charset();
        if (null !== $charset) {
            $rows[] = ['Charset', $charset, null];
        }

        return $rows;
    }

    /**
     * @return list<array{0: string, 1: string, 2: ?string}>
     */
    private function server(?Request $request): array
    {
        $rows = [
            ['Host', (string) \gethostname(), null],
            ['OS', \php_uname('s').' '.\php_uname('r'), null],
        ];

        if ($request instanceof Request && \is_string($software = $request->server->get('SERVER_SOFTWARE')) && '' !== $software) {
            $rows[] = ['Web server', $software, null];
        }

        $disk = $this->diskRow();
        if (null !== $disk) {
            $rows[] = $disk;
        }

        $load = \function_exists('sys_getloadavg') ? \sys_getloadavg() : false;
        if (\is_array($load)) {
            $rows[] = ['Load (1 / 5 / 15 min)', \implode(' / ', \array_map(static fn (float $l): string => \number_format($l, 2), $load)), null];
        }

        return $rows;
    }

    /**
     * @return ?array{0: string, 1: string, 2: ?string}
     */
    private function diskRow(): ?array
    {
        $dir = $this->kernel->getProjectDir();
        $free = @\disk_free_space($dir);
        $total = @\disk_total_space($dir);
        if (false === $free || false === $total || $total <= 0) {
            return null;
        }

        $share = $free / $total;

        return [
            'Free disk space',
            self::bytes($free).' of '.self::bytes($total).' ('.\round($share * 100).' %)',
            $share < 0.1 ? 'danger' : ($share < 0.2 ? 'warning' : 'ok'),
        ];
    }

    /**
     * @return array{0: string, 1: string, 2: ?string}
     */
    private function configuredVersionRow(string $configured, ?string $actual): array
    {
        $matches = null === $actual || $this->sameVersion($configured, $actual);

        return [
            'Configured serverVersion',
            $configured.($matches ? '' : ' (the server runs '.$actual.')'),
            $matches ? 'ok' : 'warning',
        ];
    }

    private function opcache(): bool
    {
        // Hosts like Plesk put opcache_get_status() into disable_functions; then the settings tell.
        $status = \function_exists('opcache_get_status') ? @\opcache_get_status(false) : false;

        return self::opcacheEnabled(
            \is_array($status) ? $status : null,
            \extension_loaded('Zend OPcache'),
            (string) \ini_get('opcache.enable'),
            (string) \ini_get('opcache.enable_cli'),
            \PHP_SAPI,
        );
    }

    /**
     * "ok" before the month of the date (m/Y), "warning" in its last 6 months, "danger" after it.
     */
    private function lifecycleState(string $monthYear, \DateTimeImmutable $now): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!m/Y', $monthYear);
        if (false === $date) {
            return null;
        }
        $end = $date->modify('last day of this month 23:59:59');

        if ($now > $end) {
            return 'danger';
        }

        return $now > $end->modify('-6 months') ? 'warning' : 'ok';
    }

    /**
     * Compares the version as far as it is configured (at most major and minor) and the
     * flavor (MariaDB or not): "12.3.4-MariaDB" matches "12.3.4-MariaDB-deb12", "16"
     * matches "16.4 (Debian 16.4-1)", but "5.7" doesn't match MariaDB 12.3.
     */
    private function sameVersion(string $configured, string $actual): bool
    {
        $parts = static fn (string $v): array => \preg_match('/^(?:5\.5\.5-)?(\d+)(?:\.(\d+))?/', $v, $m) ? \array_slice($m, 1) : [];
        $mariaDb = static fn (string $v): bool => false !== \stripos($v, 'mariadb');

        $wanted = $parts($configured);
        $running = $parts($actual);
        if ([] === $wanted || [] === $running) {
            return $configured === $actual;
        }

        return \array_slice($running, 0, \count($wanted)) === $wanted && $mariaDb($configured) === $mariaDb($actual);
    }

    /**
     * Whether OPcache caches this process: from opcache_get_status() if PHP allows calling it,
     * otherwise from the extension and its opcache.enable (or opcache.enable_cli) setting.
     *
     * @param ?array<mixed> $status what opcache_get_status() returned, null if it can't be called
     */
    public static function opcacheEnabled(?array $status, bool $loaded, string $enable, string $enableCli, string $sapi): bool
    {
        if (null !== $status) {
            return (bool) ($status['opcache_enabled'] ?? false);
        }

        $on = static fn (string $value): bool => \filter_var($value, \FILTER_VALIDATE_BOOLEAN);

        return $loaded && $on($enable) && ('cli' !== $sapi || $on($enableCli));
    }

    public static function bytes(float $bytes): string
    {
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $unit) {
            if ($bytes < 1024 || 'TB' === $unit) {
                return \round($bytes, 'B' === $unit ? 0 : 1).' '.$unit;
            }
            $bytes /= 1024;
        }

        return $bytes.' B';
    }
}
