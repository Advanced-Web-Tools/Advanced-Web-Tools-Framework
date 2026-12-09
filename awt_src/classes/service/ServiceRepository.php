<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: ServiceRepository.php
 * Created: 09/12/2026, 15:17
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace service;

use service\interfaces\IServiceProvider;

class ServiceRepository
{
    /** @var array<string, array{provider: IServiceProvider, name: string, service: string, implementation: string, autoload: bool}> */
    private array $services = [];
    private int $count = 0;

    /** Load the persisted snapshot for inspection or editing. */
    public function loadExisting(): void
    {
        $path = $this->storageDirectory() . DIRECTORY_SEPARATOR . 'services.php';
        if (!is_file($path)) {
            return;
        }

        $entries = require $path;
        if (!is_array($entries)) {
            throw new \UnexpectedValueException('The stored service registry must contain an array.');
        }

        $services = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)
                || !is_string($entry['name'] ?? null)
                || !is_string($entry['service'] ?? null)
                || !is_string($entry['implementation'] ?? null)) {
                throw new \UnexpectedValueException('A stored service entry requires a name, service and implementation.');
            }

            $name = trim($entry['name']);
            $service = ltrim($entry['service'], '\\');
            $implementation = ltrim($entry['implementation'], '\\');
            if ($name === '' || $service === '' || $implementation === '') {
                throw new \UnexpectedValueException('A stored service entry requires a name, service and implementation.');
            }

            $key = strtolower($service);
            if (isset($services[$key])) {
                throw new \UnexpectedValueException("The stored service registry contains multiple providers for {$service}.");
            }

            $services[$key] = [
                'provider' => new ServiceProviderBase($name, $implementation, $service),
                'name' => $name,
                'service' => $service,
                'implementation' => $implementation,
                'autoload' => ($entry['autoload'] ?? false) === true,
            ];
        }

        $this->services = $services;
        $this->count = count($services);
    }

    public function addService(IServiceProvider $serviceProvider): void
    {
        $name = trim($serviceProvider->getName());
        $service = ltrim($serviceProvider->getReplaceNamespace(), '\\');
        $implementation = ltrim($serviceProvider->getNamespace(), '\\');
        if ($name === '' || $service === '' || $implementation === '') {
            throw new \InvalidArgumentException('A service provider requires a name, service and implementation.');
        }

        $key = strtolower($service);
        if (isset($this->services[$key])) {
            throw new \LogicException("Service {$service} already has a provider ({$this->services[$key]['name']}).");
        }
        if (!class_exists($implementation)) {
            return;
        }

        $implementationClass = new \ReflectionClass($implementation);
        $autoload = true;
        if (class_exists($service) && $implementationClass->isUserDefined()) {
            $serviceClass = new \ReflectionClass($service);
            // A subclass needs the original declaration when PHP loads it.
            // An alias from the last boot reflects the implementation's name.
            $autoload = !$implementationClass->isSubclassOf($serviceClass->getName())
                && strcasecmp($implementationClass->getName(), $service) !== 0;
        }
        if (!$implementationClass->isInstantiable() || (!$autoload && !is_a($implementation, $service, true))) {
            throw new \InvalidArgumentException("{$implementation} must be an instantiable implementation of {$service}.");
        }

        $this->services[$key] = [
            'provider' => $serviceProvider,
            'name' => $name,
            'service' => $service,
            'implementation' => $implementation,
            'autoload' => $autoload,
        ];
    }

    /** @return list<IServiceProvider> */
    public function getServices(): array
    {
        return array_column($this->services, 'provider');
    }

    /** @param class-string $serviceClass */
    public function resolveClass(string $serviceClass): string
    {
        $key = strtolower(ltrim($serviceClass, '\\'));
        $implementation = $this->services[$key]['implementation'] ?? null;
        return $implementation !== null && class_exists($implementation) ? $implementation : $serviceClass;
    }

    /** Remove the mapping for an original service class. Call store() to persist the change. */
    public function removeService(string $name): void
    {
        unset($this->services[strtolower(ltrim($name, '\\'))]);
    }

    /** Compare the current mappings with the last successful startup. */
    public function storeIfChanged(): void
    {
        if ($this->count !== count($this->services)) {
            $this->store();
        }
    }

    public function store(): void
    {
        $directory = $this->storageDirectory();
        $entries = array_values($this->snapshotEntries());
        $path = $directory . DIRECTORY_SEPARATOR . 'services.php';
        $contents = "<?php\n\nreturn " . var_export($entries, true) . ";\n";
        if (is_file($path) && @file_get_contents($path) === $contents) {
            return;
        }

        $temporary = @tempnam($directory, '.services-');
        if ($temporary === false) {
            throw new \RuntimeException('Could not create a temporary service registry.');
        }

        try {
            if (dirname($temporary) !== $directory || @file_put_contents($temporary, $contents) !== strlen($contents)) {
                throw new \RuntimeException('Could not write the service registry.');
            }
            if (!@rename($temporary, $path)) {
                throw new \RuntimeException('Could not publish the service registry.');
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($path, true);
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /** @return array<string, array{name: string, service: string, implementation: string, autoload: bool}> */
    private function snapshotEntries(): array
    {
        $entries = $this->services;
        foreach (array_keys($entries) as $key) {
            unset($entries[$key]['provider']);
        }
        return $entries;
    }

    private function storageDirectory(): string
    {
        $directory = realpath(FRAMEWORK_STORAGE);
        if ($directory === false || !is_dir($directory)) {
            throw new \RuntimeException('Framework storage is unavailable.');
        }
        return $directory;
    }
}
