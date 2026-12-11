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
use service\interfaces\IServiceBindingsProvider;
use service\interfaces\IServiceRepository;

class ServiceRepository implements IServiceRepository
{

    private array $services = [];
    private array $storedProviderClasses = [];
    private const STORAGE_PATH = CONFIG . "services";

    public function getServices(): array
    {
        return $this->services;
    }

    public function getService(string $serviceName): ?IServiceProvider
    {
        return $this->services[$serviceName] ?? null;
    }

    public function removeService(string $serviceName): bool
    {
        try {
            unset($this->services[$serviceName]);
        } catch (\Exception $e) {
            return false;
        }
        return true;
    }

    public function addService(IServiceProvider $service): bool
    {
        if(isset($this->services[$service->getName()]))
            return false;
        $this->services[$service->getName()] = $service;
        return true;
    }

    public static function getStoragePath(): string
    {
        return self::STORAGE_PATH;
    }

    public function saveServices(): bool
    {
        $contents = serialize($this->services);
        if (file_put_contents(self::STORAGE_PATH, $contents, LOCK_EX) !== strlen($contents)) {
            return false;
        }
        $this->storedProviderClasses = array_map(get_class(...), $this->services);
        return true;
    }

    public function loadServices(): ?array
    {
        $contents = self::readStoredServices();
        if ($contents === null) {
            return null;
        }

        $providers = self::decodeStoredServices($contents, self::getStoredProviderClasses($contents));
        if ($providers === null) {
            return null;
        }

        $this->services = array_filter($providers, static fn ($provider) => $provider instanceof IServiceProvider);
        $this->storedProviderClasses = array_map(get_class(...), $this->services);
        return $this->services;
    }

    /** @return array<string, class-string> */
    public static function getStoredReplacements(): array
    {
        $contents = self::readStoredServices();
        if ($contents === null) {
            return [];
        }

        $replacements = [];
        foreach (self::getStoredProviderClasses($contents) as $providerClass) {
            $original = strtolower(ltrim($providerClass::getReplaceNamespace(), '\\'));
            $replacement = ltrim($providerClass::getNamespace(), '\\');
            if ($original !== '' && $replacement !== '' && strcasecmp($original, $replacement) !== 0) {
                $replacements[$original] = $replacement;
            }
        }
        return $replacements;
    }

    /** @return array<class-string, class-string> */
    public static function getStoredBindings(): array
    {
        $contents = self::readStoredServices();
        if ($contents === null) {
            return [];
        }

        $bindings = [];
        foreach (self::getStoredProviderClasses($contents) as $providerClass) {
            if (!is_subclass_of($providerClass, IServiceBindingsProvider::class)) {
                continue;
            }
            foreach ($providerClass::getServiceBindings() as $contract => $implementation) {
                $name = strtolower(ltrim($contract, '\\'));
                if (isset($bindings[$name]) && strcasecmp($bindings[$name], $implementation) !== 0) {
                    throw new \LogicException("Conflicting service providers for {$contract}.");
                }
                $bindings[$name] = $implementation;
            }
        }
        return $bindings;
    }

    private static function readStoredServices(): ?string
    {
        $handle = @fopen(self::STORAGE_PATH, 'rb');
        if ($handle === false) {
            return null;
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                return null;
            }
            $contents = stream_get_contents($handle);
            return $contents === false ? null : $contents;
        } finally {
            fclose($handle);
        }
    }

    /** @return list<class-string<IServiceProvider>> */
    private static function getStoredProviderClasses(string $contents): array
    {
        $classes = [];
        // Read the stored class names without restoring provider objects during bootstrap.
        foreach (self::decodeStoredServices($contents) ?? [] as $provider) {
            if ($provider instanceof \__PHP_Incomplete_Class) {
                $class = ((array) $provider)['__PHP_Incomplete_Class_Name'];
                if (is_subclass_of($class, IServiceProvider::class)) {
                    $classes[] = $class;
                }
            }
        }
        return $classes;
    }

    private static function decodeStoredServices(string $contents, array|false $allowedClasses = false): ?array
    {
        $services = @unserialize($contents, ['allowed_classes' => $allowedClasses]);
        return is_array($services) ? $services : null;
    }

    public function saveOnChanges(): bool
    {
        if ($this->storedProviderClasses !== array_map(get_class(...), $this->services)) {
            return $this->saveServices();
        }
        return false;
    }
}
