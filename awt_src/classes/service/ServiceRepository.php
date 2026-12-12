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
    private array $storedRegistrations = [];
    private ?string $loadedContents = null;
    private bool $storageLoaded = false;
    private static bool $storageLocked = false;
    private const STORAGE_PATH = CONFIG . "services";
    private const INACTIVE_PROVIDERS = "\0inactiveProviders";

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

    public function removeServiceByProviderName(string $providerName): bool
    {
        if ($providerName === '') {
            return false;
        }

        $removed = false;
        foreach ($this->services as $serviceName => $service) {
            if ($service->getProviderName() === $providerName) {
                unset($this->services[$serviceName]);
                $removed = true;
            }
        }
        return $removed;
    }

    public function addService(IServiceProvider $service): bool
    {
        $name = $service::getName();
        $existing = $this->services[$name] ?? null;
        if ($existing !== null) {
            // Registrations saved before provider names were tracked are completed on startup.
            if ($existing::class === $service::class && $existing->getProviderName() === '') {
                $existing->setProviderName($service->getProviderName());
            }
            return false;
        }
        $this->services[$name] = $service;
        return true;
    }

    public static function getStoragePath(): string
    {
        return self::STORAGE_PATH;
    }

    public function saveServices(): bool
    {
        return self::withStorageLock($this->saveCurrentServices(...));
    }

    public function loadServices(): ?array
    {
        $contents = self::readStoredServices();
        $this->loadedContents = $contents;
        $this->storageLoaded = true;
        if ($contents === null) {
            return null;
        }

        $providers = self::decodeStoredServices($contents, self::getStoredProviderClasses($contents));
        if ($providers === null) {
            return null;
        }

        $this->services = array_filter($providers, static fn ($provider) => $provider instanceof IServiceProvider);
        $this->storedRegistrations = $this->getRegistrations();
        return $this->services;
    }

    /** Removes a package's active registrations while keeping the providers available for uninstall. */
    public static function removeStoredServicesByProviderName(string $providerName): void
    {
        self::updateStoredProviders($providerName);
    }

    public static function disableStoredServicesByProviderName(string $providerName): void
    {
        self::updateStoredProviders($providerName, hook: 'onDisable');
    }

    public static function uninstallStoredServicesByProviderName(string $providerName): void
    {
        self::removeStoredServicesByProviderName($providerName);
        self::updateStoredProviders($providerName, hook: 'onUninstall');
    }

    /** @param 'onDisable'|'onUninstall'|null $hook */
    private static function updateStoredProviders(string $providerName, ?string $hook = null): void
    {
        $uninstall = $hook === 'onUninstall';
        if (!self::withStorageLock(static function () use ($providerName, $uninstall, $hook): bool {
            $contents = self::readStoredServices();
            if ($contents === null) {
                return !file_exists(self::STORAGE_PATH);
            }

            $stored = self::decodeStoredServices($contents);
            if ($stored === null) {
                return false;
            }

            $providers = self::decodeStoredServices($contents, self::getProviderClasses($stored));
            if ($providers === null) {
                return false;
            }

            $inactive = $providers[self::INACTIVE_PROVIDERS] ?? [];
            unset($providers[self::INACTIVE_PROVIDERS]);
            $repository = new self();
            $repository->services = array_filter($providers, static fn ($provider) => $provider instanceof IServiceProvider);
            $registered = $repository->services;
            $repository->removeServiceByProviderName($providerName);
            $removed = array_diff_key($registered, $repository->services);
            $previous = [];
            if (isset($inactive[$providerName])) {
                $archive = $inactive[$providerName];
                $classes = $uninstall ? self::getStoredProviderClasses($archive) : false;
                $previous = self::decodeStoredServices($archive, $classes);
                if ($previous === null) {
                    return false;
                }
            }
            if ($removed === [] && (!$uninstall || $previous === [])) {
                return true;
            }

            if ($hook !== null) {
                $hookProviders = $uninstall ? array_replace($previous, $removed) : $removed;
                $action = $uninstall ? 'Uninstall' : 'Disable';
                foreach ($hookProviders as $name => $provider) {
                    try {
                        $provider->$hook();
                    } catch (\Throwable $error) {
                        throw new \RuntimeException("{$action} hook for service {$name}: " . $error->getMessage(), 0, $error);
                    }
                }
            }

            if ($uninstall) {
                unset($inactive[$providerName]);
            } else {
                $inactive[$providerName] = serialize(array_replace($previous, $removed));
            }

            $providers = array_diff_key($providers, $removed);
            return self::writeStoredServices(self::encodeStoredServices($providers, $inactive));
        })) {
            throw new \RuntimeException("Failed to remove stored services for package {$providerName}.");
        }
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

    private static function withStorageLock(callable $operation): bool
    {
        if (self::$storageLocked) {
            return false;
        }
        $handle = @fopen(self::STORAGE_PATH . '.lock', 'c');
        if ($handle === false) {
            return false;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return false;
            }
            self::$storageLocked = true;
            return $operation();
        } finally {
            self::$storageLocked = false;
            fclose($handle);
        }
    }

    private static function writeStoredServices(string $contents): bool
    {
        $temporary = self::STORAGE_PATH . '-' . bin2hex(random_bytes(16));
        try {
            return @file_put_contents($temporary, $contents) === strlen($contents)
                && @rename($temporary, self::STORAGE_PATH);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** @return list<class-string<IServiceProvider>> */
    private static function getStoredProviderClasses(string $contents): array
    {
        return self::getProviderClasses(self::decodeStoredServices($contents) ?? []);
    }

    /** @return list<class-string<IServiceProvider>> */
    private static function getProviderClasses(array $providers): array
    {
        $classes = [];
        // Read the stored class names without restoring provider objects during bootstrap.
        foreach ($providers as $provider) {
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

    private static function encodeStoredServices(array $services, array $inactive): string
    {
        if ($inactive !== []) {
            $services[self::INACTIVE_PROVIDERS] = $inactive;
        }
        return serialize($services);
    }

    public function saveOnChanges(?callable $canSave = null): bool
    {
        if ($this->storedRegistrations === $this->getRegistrations()) {
            return false;
        }

        return self::withStorageLock(function () use ($canSave): bool {
            if ($this->storageLoaded) {
                $contents = self::readStoredServices();
                if ($this->loadedContents !== $contents || ($contents === null && file_exists(self::STORAGE_PATH))) {
                    return false;
                }
            }
            return ($canSave === null || $canSave()) && $this->saveCurrentServices();
        });
    }

    private function saveCurrentServices(): bool
    {
        $storedContents = self::readStoredServices();
        $stored = $storedContents === null ? [] : self::decodeStoredServices($storedContents);
        $contents = self::encodeStoredServices($this->services, $stored[self::INACTIVE_PROVIDERS] ?? []);
        if (!self::writeStoredServices($contents)) {
            return false;
        }
        $this->loadedContents = $contents;
        $this->storageLoaded = true;
        $this->storedRegistrations = $this->getRegistrations();
        return true;
    }

    private function getRegistrations(): array
    {
        return array_map(
            static fn (IServiceProvider $service) => [$service::class, $service->getProviderName()],
            $this->services
        );
    }
}
