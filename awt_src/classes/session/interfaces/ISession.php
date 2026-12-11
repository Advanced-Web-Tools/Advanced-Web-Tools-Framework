<?php
/*
 *  Copyright (c) 2026 Stefan Crkvenjakov
 *  Username: stefan
 *  GitHub: https://github.com/ElStefanos
 *
 * File: ISession.php
 * Created: 11/12/2026, 13:31
 *
 * This file is part of the Advanced-Web-Tools-Framework project.
 * All rights reserved.
 *
 *
 */

namespace session\interfaces;

interface ISession
{

    /**
     * Initializes and manages session handling.
     *
     * - Starts the session if it’s not already active.
     * - Configures session cookie parameters such as SameSite, Secure, and HttpOnly based on configuration.
     * - Tracks session start time and manages session expiration and ID regeneration.
     * - Retains retired IDs briefly for concurrent or cancelled requests.
     * - Rejects expired sessions and retired IDs after the grace period.
     *
     * @return bool False when the session has expired or its retired ID is too old.
     *
     * @deprecated Will be removed in future versions and replaced with the start() method in the SessionHandler.
     */
    #[\Deprecated(message: "Will be replaced with start()", since: "27.4.0")]
    public function SessionHandler(): bool;

    #[\Deprecated(message: "Will be replaced with clear()", since: "27.4.0")]
    public function sessionClearing(): void;


    #[\Deprecated(message: "Will be removed", since: "27.4.0")]
    public function sessionDumper(): void;

    /**
     * Starts the session
     * @return bool
     */
    public static function start(): bool;


    /**
     * Retrieves a value from the session
     * @param string $key The key of the value to retrieve
     * @return mixed The value associated with the key, or null if the key does not exist
     */
    public static function get(string $key): mixed;


    /**
     * Sets a value in the session
     * @param string $key The key to associate with the value
     * @param mixed $value The value to store in the session
     * @param bool $replace Whetehr to replace existing values. If not true any trial of setting values to existing keys will be prevented.
     * @return bool True if the value was successfully set, false otherwise
     */
    public static function set(string $key, mixed $value, bool $replace = true): bool;


    /**
     * Destroys the session
     * @return bool
     */
    public static function end(): bool;

    /**
     * Clears the session without destroying it
     */
    public static function clear(): void;

    public static function exists(string $key): bool;
}