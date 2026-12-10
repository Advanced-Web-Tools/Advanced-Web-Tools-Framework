<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: IServiceProvider.php
 * Created: 09/12/2026, 15:06
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace service\interfaces;

interface IServiceProvider
{

    /**
     * Returns the name of the service provider.
     *
     * @return string
     */

    public static function getName(): string;


    /**
     * Returns the fully qualified class name of the provided implementation.
     * A standalone replacement must support the original class's public API and
     * load without referencing the original class. Subclasses and interface
     * implementations are available through explicit service resolution.
     * @return class-string
     */
    public static function getNamespace(): string;


    /**
     * Returns the fully qualified class or interface name of the service to replace.
     * @return class-string
     * @return string
     * */

    public static function getReplaceNamespace(): string;
}
