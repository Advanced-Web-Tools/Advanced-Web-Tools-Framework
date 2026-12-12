<?php

/**
 * Handles the authentication process for an administrator user.
 * This class is responsible for verifying administrator credentials,
 * initializing sessions, and maintaining session data after successful authentication.
 *
 * Extends the SessionHandler for session management functionality.
 */

namespace admin;

use dbms\facade\DataBase;
use session\SessionHandler;

/**
 * Handles administrative authentication within the system.
 *
 * The AdminAuthentication class extends the functionality of the
 * SessionHandler class and is responsible for verifying administrator
 * credentials and managing authenticated admin sessions.
 */
final class AdminAuthentication extends SessionHandler
{
    private string $userName;
    private string $password;

    private DataBase $database;

    /**
     * Constructor method for AdminAuthentication.
     *
     * Initializes the userName and password properties and creates
     * a new instance of DataBase for database interactions.
     *
     * @param string $userName The username of the administrator.
     * @param string $password The password of the administrator.
     */
    public function __construct(string $userName, string $password)
    {
        $this->userName = $userName;
        $this->password = $password;
        $this->database = new DataBase();
    }

    /**
     * Authenticates the administrator by verifying the username and
     * password against the database.
     *
     * Loads the administrator by username and verifies the stored password
     * hash. Legacy hashes and outdated costs are upgraded after verification.
     * Successful authentication initializes the administrator session.
     *
     * @return bool Returns true if authentication is successful,
     * false otherwise.
     */
    public function authenticate(): bool
    {
        $admin = $this->database->source('awt_admin')->whereEquals('username', $this->userName)->first();
        if ($admin === null || !AdminPassword::verify($this->password, $admin['password'])) {
            return false;
        }

        if (AdminPassword::needsRehash($admin['password'])) {
            $password = AdminPassword::hash($this->password);
            $filters = $this->database->connection()->filters();
            $query = $this->database->source('awt_admin')->where($filters::allOf(
                $filters::eq('id', $admin['id']),
                $filters::eq('password', $admin['password']),
            ));
            if (!$this->database->updateMatching($query, ['password' => $password])) {
                return false;
            }
        }

        self::start();
        self::set('admin', [
            'id' => $admin['id'],
            'username' => $admin['username'],
            'permission' => $admin['permission_level'],
            'token' => $admin['token'],
        ]);

        $this->database->source('awt_admin')->whereEquals('id', $admin['id'])
            ->update(['last_logged_ip' => $_SERVER['REMOTE_ADDR'] ?? null]);

        return true;
    }
}
