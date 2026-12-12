<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: ServiceProviderBase.php
 * Created: 12/12/2026, 23:11
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace service;


use service\interfaces\IServiceProvider;

abstract class ServiceProviderBase implements IServiceProvider
{

    private string $providerName = '';

    /**
     * @inheritDoc
     */
    public function setProviderName(string $providerName): void
    {
        $this->providerName = $providerName;
    }

    /**
     * @inheritDoc
     */
    public function getProviderName(): string
    {
        return $this->providerName;
    }

    /**
     * Executed when the package or service is disabled
     * @return void
     */
    public function onDisable(): void
    {
        // TODO: Implement onDisable() method.
    }

    /**
     * Executed when the package or service is enabled
     * @return void
     */
    public function onEnable(): void
    {
        // TODO: Implement onEnable() method.
    }

    /**
     * Executed when the package is removed
     * @return void
     */
    public function onUninstall(): void
    {

    }
}
