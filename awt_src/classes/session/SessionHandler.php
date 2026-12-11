<?php

namespace session;

use session\interfaces\ISession;
use setting\Config;

class SessionHandler implements ISession
{
    private const ROTATION_GRACE_SECONDS = 60;
    private int $time;


    public function SessionHandler(): bool
    {
        return self::start();
    }

    public function sessionClearing(): void
    {
        self::clear();
    }

    public function sessionDumper(): void
    {
        var_dump($_SESSION);
    }

    public static function start(): bool
    {
        if (session_status() === PHP_SESSION_NONE) {

            $time = time();

            $sameSite = Config::getConfig("AWT", "Session SameSite")->getValue();
            $sameSite = ($sameSite == 'true') ? "Strict" : "Lax";

            $secure = Config::getConfig("AWT", "Session HTTPS Only")->getValue() == 'true';
            $httpOnly = Config::getConfig("AWT", "Session HTTP Only")->getValue() == 'true';

            session_set_cookie_params([
                "SameSite" => $sameSite,
                "Secure" => $secure,
                "HttpOnly" => $httpOnly
            ]);

            $res = session_start();

            $_SESSION['sessionInfo']['started'] = $_SESSION['sessionInfo']['started'] ?? $time;
            $retiredAt = $_SESSION['sessionInfo']['retired_at'] ?? null;

            $interval = max(1, (int)(Config::getConfig('AWT', 'Session ID Regeneration Time')?->getValue() ?? 900));
            $lastRotation = $_SESSION['sessionInfo']['regenerate_id'] ?? $time;
            $_SESSION['sessionInfo']['regenerate_id'] = $lastRotation;

            if ($retiredAt !== null && $time - (int)$retiredAt >= self::ROTATION_GRACE_SECONDS) {
                self::clear();
                return false;
            }

            if (isset($_SESSION['sessionInfo']['expires'])) {
                if ($_SESSION['sessionInfo']['expires'] < $time) {
                    self::clear();
                    return false;
                } else {
                    $_SESSION['sessionInfo']['expires'] = $time + (int)Config::getConfig("AWT", "Session ID Regeneration Time")->getValue();
                }


                if (($retiredAt !== null || $time - (int)$lastRotation >= $interval) && !headers_sent()) {
                    // Save the retirement deadline in the old session, then remove it only
                    // from the new one. Losing Set-Cookie must not immediately log out a
                    // concurrent request still carrying the old ID.
                    $_SESSION['sessionInfo']['retired_at'] = $retiredAt ?? $time;
                    if (session_regenerate_id(false)) {
                        unset($_SESSION['sessionInfo']['retired_at']);
                        $_SESSION['sessionInfo']['regenerate_id'] = $time;
                    } elseif ($retiredAt === null) {
                        unset($_SESSION['sessionInfo']['retired_at']);
                    }
                }


                return $res;
            }
        }
        return false;
    }

    public static function get(string $key): mixed
    {
        return $_SESSION[$key] ?? null;
    }

    public static function set(string $key, mixed $value, bool $replace = true): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        if ($replace === true) {
            $_SESSION[$key] = $value;
            return true;
        }

        if (!$replace && isset($_SESSION[$key])) {
            return false;
        }


        $_SESSION[$key] = $value;
        return true;
    }

    public static function end(): bool
    {
        self::clear();
        return session_destroy();
    }

    public static function clear(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            foreach ($_SESSION as $key => $value) {
                unset($_SESSION[$key]);
            }
        }
    }

    public static function exists(string $key): bool
    {
        return isset($_SESSION[$key]);
    }
}
