<?php

declare(strict_types=1);

namespace Elkuku\SymfonyUtils\Service;

/**
 * Reads a Doctrine DBAL connection without depending on doctrine/dbal: the bundle works
 * without Doctrine, so the connection is any object with the DBAL methods used here.
 *
 * @internal
 */
final readonly class DatabaseConnection
{
    public function __construct(private object $connection)
    {
    }

    /**
     * The short class name of the platform, e.g. "MariaDB110700Platform".
     *
     * @throws \Throwable if the database can't be reached
     */
    public function platformName(): string
    {
        $platform = $this->call('getDatabasePlatform');
        if (!\is_object($platform)) {
            throw new \UnexpectedValueException('The connection returned no database platform.');
        }

        return new \ReflectionClass($platform)->getShortName();
    }

    /**
     * The version the server reports, e.g. "12.3.4-MariaDB-deb12".
     *
     * @throws \Throwable if the database can't be reached
     */
    public function serverVersion(): string
    {
        $version = $this->call('getServerVersion');
        if (!\is_scalar($version)) {
            throw new \UnexpectedValueException('The connection returned no server version.');
        }

        return (string) $version;
    }

    public function databaseName(): ?string
    {
        return $this->nonEmptyString($this->call('getDatabase'));
    }

    /**
     * The serverVersion of the connection parameters (or of its primary, with read replicas).
     */
    public function configuredServerVersion(): ?string
    {
        $params = $this->params();
        $primary = $params['primary'] ?? null;

        return $this->nonEmptyString($params['serverVersion'] ?? null)
            ?? (\is_array($primary) ? $this->nonEmptyString($primary['serverVersion'] ?? null) : null);
    }

    public function driver(): ?string
    {
        $params = $this->params();

        return $this->nonEmptyString($params['driver'] ?? null) ?? $this->nonEmptyString($params['driverClass'] ?? null);
    }

    public function charset(): ?string
    {
        return $this->nonEmptyString($this->params()['charset'] ?? null);
    }

    /**
     * @return array<mixed>
     */
    private function params(): array
    {
        $params = \method_exists($this->connection, 'getParams') ? $this->connection->getParams() : [];

        return \is_array($params) ? $params : [];
    }

    private function call(string $method): mixed
    {
        if (!\method_exists($this->connection, $method)) {
            throw new \BadMethodCallException(\sprintf('The connection has no %s() method.', $method));
        }

        return $this->connection->{$method}();
    }

    private function nonEmptyString(mixed $value): ?string
    {
        return \is_string($value) && '' !== $value ? $value : null;
    }
}
