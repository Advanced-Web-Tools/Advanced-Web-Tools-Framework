<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: IServiceRepository.php
 * Created: 10/12/2026, 14:18
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace service\interfaces;

interface IServiceRepository
{
    public function getServices(): array;
    public function getService(string $serviceName): ?IServiceProvider;
    public function removeService(string $serviceName): bool;
    /** Removes all services registered by this provider. Returns whether any were removed. */
    public function removeServiceByProviderName(string $providerName): bool;
    public function addService(IServiceProvider $service): bool;
    public static function getStoragePath(): string;
    public function saveServices(): bool;
    public function loadServices(): ?array;
    public function saveOnChanges(): bool;
}
