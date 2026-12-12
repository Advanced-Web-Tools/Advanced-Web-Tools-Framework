<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use session\SessionHandler;
use setting\model\SettingModel;

final class SessionHandlerTest extends TestCase
{
    private ?array $originalSession = null;

    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $this->originalSession = $_SESSION;
        }
        $this->seedRegenerationConfig();
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = $this->originalSession ?? [];
    }

    public function testExpiredSessionIsClearedAndRejected(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        $_SESSION = [
            'user_id' => 42,
            'sessionInfo' => [
                'started' => time() - 1000,
                'expires' => time() - 10,
                'regenerate_id' => time(),
            ],
        ];

        $handler = new SessionHandler();
        self::assertFalse($handler->SessionHandler());
        self::assertSame([], $_SESSION);
    }

    public function testValidSessionExtendsSlidingExpiry(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }

        $now = time();
        $_SESSION = [
            'sessionInfo' => [
                'started' => $now - 60,
                'expires' => $now + 100,
                'regenerate_id' => $now,
            ],
        ];

        $handler = new SessionHandler();
        self::assertTrue($handler->SessionHandler());
        self::assertGreaterThanOrEqual($now + 900, $_SESSION['sessionInfo']['expires']);
    }

    private function seedRegenerationConfig(): void
    {
        if (defined('SETT_AWT_SESSION_ID_REGENERATION_TIME')) {
            return;
        }
        $setting = (new ReflectionClass(SettingModel::class))->newInstanceWithoutConstructor();
        $setting->value = '900';
        define('SETT_AWT_SESSION_ID_REGENERATION_TIME', $setting);
    }
}
