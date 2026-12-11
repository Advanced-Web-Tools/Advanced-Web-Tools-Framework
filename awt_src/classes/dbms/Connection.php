<?php

namespace dbms;

use dbms\exceptions\ProviderException;
use dbms\exceptions\SourceException;
use dbms\interfaces\IAdapterFactory;
use dbms\interfaces\IConnection;
use dbms\interfaces\IDatabaseConnection;
use dbms\interfaces\ISourcesList;

class Connection implements IConnection
{
    /** @var array<string, IDatabaseConnection> */
    private array $opened = [];

    public function __construct(
        private readonly array $configurations,
        private readonly array $bindings,
    ) {}

    public function open(string $name = 'default'): IDatabaseConnection
    {
        if (isset($this->opened[$name])) {
            return $this->opened[$name];
        }
        $configuration = $this->configurations[$name] ?? throw new ProviderException("Unknown database connection {$name}.");
        $services = ServiceResolver::create(ServiceResolver::merge($this->bindings, $configuration['bindings'] ?? []));

        $catalog = $services->implementation(ISourcesList::class);
        $sources = new $catalog();
        foreach ($configuration['sources'] ?? [] as $source) {
            if (!$sources->addSource($source)) {
                throw new SourceException("Duplicate source {$source->name} on connection {$name}.");
            }
        }

        $factory = $services->implementation(IAdapterFactory::class);
        $adapter = (new $factory())->connect($configuration['options'] ?? [], $services, $sources);
        $connection = $services->implementation(IDatabaseConnection::class);
        return $this->opened[$name] = new $connection($services, $adapter, $sources);
    }
}
