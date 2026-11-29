<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Security;

/**
 * Application secret helpers (HMAC tokens, cookie signing material).
 */
final class Secret
{
    public function __construct(private readonly string $secret)
    {
    }

    public function raw(): string
    {
        return $this->secret;
    }

    public function isInsecureDefault(): bool
    {
        return $this->secret === ''
            || str_contains($this->secret, 'change-me')
            || str_contains($this->secret, 'dev-insecure');
    }

    public function hashToken(string $token): string
    {
        return hash_hmac('sha256', $token, $this->secret);
    }

    public function equalsHash(string $token, string $hash): bool
    {
        return hash_equals($hash, $this->hashToken($token));
    }
}
