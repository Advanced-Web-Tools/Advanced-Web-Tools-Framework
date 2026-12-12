<?php

/**
 * Class AdminModel
 * Represents an administrative user with properties such as username, email,
 * permission level, role, and session management. Provides methods for managing
 * user information, including updating credentials, roles, profile details, and
 * registering a new admin user.
 */

namespace admin\model;

use admin\AdminPassword;
use dbms\exceptions\DBMSException;
use dbms\facade\DataBase;

use model\Model;

use session\SessionHandler;

/**
 * Class AdminModel
 *
 * Represents an administrative user with various properties and methods for managing user data,
 * including authentication, session handling, and role-based permissions.
 */
class AdminModel extends Model
{
    public ?int $id = null;

    public ?string $username;
    public ?string $profile_picture;
    public ?int $permission_level;
    public ?string $token = null;

    public ?string $firstname;
    public ?string $lastname;
    public ?string $email;

    public ?string $role;
    public ?string $password;
    private array $roles = [
        "Admin",
        "Moderator",
        "Author",
    ];

    public ?array $hiddenProperties = ['password', 'token'];
    public array $blacklistedProperties = ['role'];

    public function __construct(?int $id = null, bool $manual = false, ?DataBase $database = null)
    {
        if ($id === null && !$manual) {
            SessionHandler::start();
            $id = isset(SessionHandler::get('admin')['id']) ? (int) SessionHandler::get('admin')['id'] : null;
        }

        parent::__construct($manual ? null : $id, 'awt_admin', database: $database);
        if (isset($this->permission_level)) {
            $this->setRole();
        }
    }

    public function setID(int $id): self
    {
        $this->id = $id;
        $this->setSelectorValue($id);
        return $this;
    }

    public function setUsername(string $username): self
    {
        $this->username = $username;
        return $this;
    }

    public function setProfilePicture(?string $profile_picture): self
    {
        $this->profile_picture = $profile_picture;
        return $this;
    }

    public function setPermLevel(int $permission_level): self
    {
        $this->permission_level = $permission_level;
        $this->setRole();
        return $this;
    }

    public function setPassword(string $password): self
    {
        $this->password = AdminPassword::hash($password);

        return $this;
    }

    public function setEmail(string $email): self
    {
        $this->email = $email;
        return $this;
    }

    public function setRole(): self
    {
        $this->role = $this->roles[$this->permission_level] ?? null;
        return $this;
    }

    public function setToken(string $token): self
    {
        $this->token = $token;
        return $this;
    }

    public function setFirstname(string $firstname): self
    {
        $this->firstname = $firstname;
        return $this;
    }

    public function setLastname(string $lastname): self
    {
        $this->lastname = $lastname;
        return $this;
    }

    public function createToken(): self
    {
        $this->token = hash("SHA512", time() . $this->password);

        return $this;
    }

    public function changePassword(string $oldPassword, string $newPassword): bool
    {
        if ($this->selectorValue === null || !isset($this->password)
            || !AdminPassword::verify($oldPassword, $this->password)) {
            return false;
        }

        $filters = $this->db->connection()->filters();
        $query = $this->db->source($this->source)->where($filters::allOf(
            $filters::eq('id', (int) $this->selectorValue),
            $filters::eq('password', $this->password),
        ));
        $hash = AdminPassword::hash($newPassword);
        if (!$this->db->updateMatching($query, ['password' => $hash])) {
            return false;
        }

        $this->password = $hash;
        return true;
    }

    public function register(): int|false
    {
        try {
            $id = $this->save();
            return $id === null ? false : (int) $id;
        } catch (DBMSException) {
            return false;
        }
    }
}
