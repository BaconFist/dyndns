<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Http;

use Baconfist\Dyndns\Support\Ip;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Per-request bag: session, current user, locale, flash messages, CSRF.
 */
final class RequestContext
{
    public ?string $sessionId = null;

    /** @var array<string, mixed>|null */
    public ?array $session = null;

    /** @var array<string, mixed>|null */
    public ?array $user = null;

    public string $locale = 'en';

    /** Only honour X-Forwarded-For when a trusted reverse proxy is in front. */
    public bool $trustForwarded = false;

    /** @var list<string> Exact IPs or CIDRs of reverse proxies allowed to set XFF */
    public array $trustedProxies = [];

    /** @var list<array{type:string,message:string,help?:list<string>,code?:string}> */
    public array $flashes = [];

    public function __construct(public readonly ServerRequestInterface $request)
    {
    }

    public function isAuthenticated(): bool
    {
        return $this->user !== null;
    }

    public function isAdmin(): bool
    {
        return ($this->user['role'] ?? '') === 'admin';
    }

    public function method(): string
    {
        return strtoupper($this->request->getMethod());
    }

    public function path(): string
    {
        return $this->request->getUri()->getPath() ?: '/';
    }

    /**
     * @return array<string, mixed>
     */
    public function query(): array
    {
        return $this->request->getQueryParams();
    }

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        $parsed = $this->request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }

        $raw = (string) $this->request->getBody();
        if ($raw === '') {
            return [];
        }

        $contentType = strtolower($this->request->getHeaderLine('Content-Type'));
        if (str_contains($contentType, 'application/json') || str_starts_with(ltrim($raw), '{') || str_starts_with(ltrim($raw), '[')) {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [];
            }

            return is_array($decoded) ? $decoded : [];
        }

        parse_str($raw, $out);

        return is_array($out) ? $out : [];
    }

    public function input(string $key, mixed $default = null): mixed
    {
        $body = $this->body();
        if (array_key_exists($key, $body)) {
            return $body[$key];
        }
        $query = $this->query();

        return $query[$key] ?? $default;
    }

    public function clientIp(): ?string
    {
        $server = $this->request->getServerParams();
        $remote = isset($server['REMOTE_ADDR']) ? (string) $server['REMOTE_ADDR'] : null;

        if (!$this->trustForwarded || $remote === null) {
            return $remote;
        }

        // Only trust XFF when the immediate peer is a configured proxy.
        if ($this->trustedProxies === [] || !Ip::isTrustedProxy($remote, $this->trustedProxies)) {
            return $remote;
        }

        $forwarded = $this->request->getHeaderLine('X-Forwarded-For');
        if ($forwarded === '') {
            return $remote;
        }

        $parts = array_values(array_filter(array_map('trim', explode(',', $forwarded))));
        if ($parts === []) {
            return $remote;
        }

        // Walk right→left: skip trusted proxies, return first client hop.
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $candidate = $parts[$i];
            if (filter_var($candidate, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            if (Ip::isTrustedProxy($candidate, $this->trustedProxies)) {
                continue;
            }

            return $candidate;
        }

        return $remote;
    }

    public function cookie(string $name): ?string
    {
        $cookies = $this->request->getCookieParams();

        return isset($cookies[$name]) ? (string) $cookies[$name] : null;
    }

    /**
     * @param list<string> $help
     */
    public function flash(string $type, string $message, array $help = [], ?string $code = null): void
    {
        $this->flashes[] = [
            'type' => $type,
            'message' => $message,
            'help' => $help,
            'code' => $code,
        ];
    }
}
