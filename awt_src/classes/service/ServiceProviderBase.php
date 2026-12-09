<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: ServiceProviderBase.php
 * Created: 09/12/2026, 15:25
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace service;

use exception\AWTException;
use service\interfaces\IServiceProvider;

class ServiceProviderBase implements IServiceProvider
{
    public string $name;
    public string $namespace;
    public string $replacing;

    public function __construct(string $name, string $namespace, string $replacing)
    {
        $this->name = $name;
        $this->namespace = $namespace;
        $this->replacing = $replacing;
    }

    /**
     * @throws AWTException on empty name
     */
    public function getName(): string
    {
        if(empty($this->name)) {
            throw new AWTException("Service provider name is empty");
        }

        return $this->name;
    }


    public function getNamespace(): string
    {
        if(empty($this->namespace)) {
            throw new AWTException("The namespace of service being provided is empty");
        }

        return $this->namespace;
    }

    public function getReplaceNamespace(): string
    {

        if(empty($this->replacing)) {
            throw new AWTException("The namespace of service being replaced is empty");
        }

        return $this->replacing;
    }
}