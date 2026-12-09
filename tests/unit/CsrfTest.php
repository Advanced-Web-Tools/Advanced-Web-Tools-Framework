<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use router\interface\ICsrfTokenStore;
use router\security\Csrf;

final class CsrfTest extends TestCase
{
    public function testGeneratesPersistsAndValidatesToken(): void
    {
        $store = new class implements ICsrfTokenStore {
            private array $tokens = [];
            public function get(string $name): ?string { return $this->tokens[$name] ?? null; }
            public function put(string $name, string $token): void { $this->tokens[$name] = $token; }
        };

        $csrf = new Csrf($store);
        $token = $csrf->token();

        self::assertSame(64, strlen($token));
        self::assertSame($token, $csrf->token());
        self::assertTrue($csrf->validateToken($token));
        self::assertFalse($csrf->validateToken('wrong-token'));
        self::assertFalse($csrf->validateToken(null));

        $newToken = $csrf->regenerate();
        self::assertNotSame($token, $newToken);
        self::assertTrue($csrf->validateToken($newToken));
        self::assertFalse($csrf->validateToken($token));
    }
}
