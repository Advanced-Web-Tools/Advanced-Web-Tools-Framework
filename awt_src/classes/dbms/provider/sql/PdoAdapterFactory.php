<?php

namespace dbms\provider\sql;

use dbms\exceptions\ProviderException;
use dbms\interfaces\IAdapterFactory;
use dbms\interfaces\IDatabaseAdapter;
use dbms\interfaces\IServiceResolver;
use dbms\interfaces\ISourcesList;
use PDO;
use PDOException;

abstract class PdoAdapterFactory implements IAdapterFactory
{
    abstract protected function driver(): string;

    abstract protected function dsn(array $options): string;

    abstract protected function configurePdo(PDO $pdo): void;

    public function connect(array $options, IServiceResolver $services, ISourcesList $sources): IDatabaseAdapter
    {
        $driver = $this->driver();
        try {
            $pdo = $options['pdo'] ?? $this->openPdo($options);
            if (!$pdo instanceof PDO || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== $driver) {
                throw new ProviderException("This provider requires a PDO connection using the {$driver} driver.");
            }
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
            $this->configurePdo($pdo);
        } catch (PDOException $error) {
            throw new ProviderException("Unable to open the {$driver} SQL connection.", previous: $error);
        }

        $compiler = $services->implementation(ISqlCompiler::class);
        $adapter = $services->implementation(ISqlAdapter::class);
        return new $adapter($pdo, new $compiler($driver, $sources), $sources, $driver);
    }

    private function openPdo(array $options): PDO
    {
        $driver = $this->driver();
        $options = array_replace($this->frameworkOptions($options), $options);
        $dsn = $options['dsn'] ?? $this->dsn($options);
        if (!is_string($dsn) || !str_starts_with($dsn, $driver . ':')) {
            throw new ProviderException("The DSN for this provider must start with {$driver}:.");
        }
        if (!in_array($driver, PDO::getAvailableDrivers(), true)) {
            throw new ProviderException("The pdo_{$driver} PHP driver is unavailable.");
        }
        return PDO::connect($dsn, $options['username'] ?? null, $options['password'] ?? null);
    }

    private function frameworkOptions(array $options): array
    {
        if (!defined('DB_TYPE') || !defined('DB_NAME')
            || isset($options['dsn']) || isset($options['path']) || isset($options['host'])
            || isset($options['port']) || isset($options['database'])) {
            return [];
        }

        $driver = match (strtolower(DB_TYPE)) {
            'mariadb' => 'mysql',
            'postgresql' => 'pgsql',
            default => strtolower(DB_TYPE),
        };
        if ($driver !== $this->driver()) {
            return [];
        }
        if ($driver === 'sqlite') {
            return ['path' => DB_NAME];
        }
        return [
            'host' => defined('DB_HOSTNAME') ? DB_HOSTNAME : 'localhost',
            'database' => DB_NAME,
            'username' => defined('DB_USERNAME') ? DB_USERNAME : null,
            'password' => defined('DB_PASSWORD') ? DB_PASSWORD : null,
        ];
    }

    protected function serverDsn(array $options): string
    {
        $host = $options['host'] ?? 'localhost';
        $database = $options['database'] ?? null;
        foreach ([$host, $database] as $part) {
            if (!is_string($part) || $part === '' || preg_match('/[;\s\x00\x27\x5c]/', $part)) {
                throw new ProviderException('Provide a host and database name, or an explicit SQL DSN.');
            }
        }
        $dsn = $this->driver() . ":host={$host};dbname={$database}";
        if (isset($options['port'])) {
            $port = filter_var($options['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if ($port === false) {
                throw new ProviderException('The SQL connection port must be an integer between 1 and 65535.');
            }
            $dsn .= ";port={$port}";
        }
        return $dsn;
    }
}
