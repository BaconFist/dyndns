<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Http;

use React\Http\Message\Response;

/**
 * JSON / cookie / redirect helper for the Vue UI and DynDNS update API.
 */
final class HtmlRenderer
{
    public function __construct(
        private readonly bool $secureCookies = false,
        private readonly int $sessionLifetime = 86400,
    ) {
    }

    public function redirect(string $location, ?string $sessionId = null): Response
    {
        $headers = ['Location' => $location];
        if ($sessionId !== null) {
            $headers['Set-Cookie'] = $this->sessionCookie($sessionId);
        }

        return new Response(302, $headers);
    }

    public function redirectWithClearCookie(string $location): Response
    {
        return new Response(302, [
            'Location' => $location,
            'Set-Cookie' => 'dyndns_session=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0'
                . ($this->secureCookies ? '; Secure' : ''),
        ]);
    }

    public function text(string $body, int $status = 200, array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'text/plain; charset=utf-8'], $body);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string|list<string>> $headers
     */
    public function json(array $data, int $status = 200, array $headers = []): Response
    {
        return new Response(
            $status,
            $headers + ['Content-Type' => 'application/json; charset=utf-8'],
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    public function buildSessionCookie(string $sessionId): string
    {
        return $this->sessionCookie($sessionId);
    }

    private function sessionCookie(string $sessionId): string
    {
        return sprintf(
            'dyndns_session=%s; Path=/; HttpOnly; SameSite=Lax; Max-Age=%d%s',
            urlencode($sessionId),
            max(60, $this->sessionLifetime),
            $this->secureCookies ? '; Secure' : '',
        );
    }

    public function csrfCookie(string $token): string
    {
        return 'dyndns_csrf=' . urlencode($token)
            . '; Path=/; HttpOnly; SameSite=Lax; Max-Age=86400'
            . ($this->secureCookies ? '; Secure' : '');
    }
}
