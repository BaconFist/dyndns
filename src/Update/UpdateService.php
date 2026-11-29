<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Update;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Domain\DomainRepository;
use Baconfist\Dyndns\Domain\HostRepository;
use Baconfist\Dyndns\Security\RateLimiter;
use Baconfist\Dyndns\Support\AppError;
use Baconfist\Dyndns\Support\Hostname;
use Baconfist\Dyndns\Support\Ip;
use Baconfist\Dyndns\User\UserRepository;
use Psr\Log\LoggerInterface;

/**
 * DynDNS update protocol handler (compatible with common /nic/update clients).
 *
 * Updates the user domain whose pattern equals the hostname (merged hosts workflow).
 * Legacy host rows are still accepted for backward compatibility.
 */
final class UpdateService
{
    public function __construct(
        private readonly HostRepository $hosts,
        private readonly DomainRepository $domains,
        private readonly UserRepository $users,
        private readonly Database $db,
        private readonly LoggerInterface $logger,
        private readonly RateLimiter $rateLimiter,
        private readonly int $rateLimitPerMinute = 60,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     * @return array{code:string,body:string,http:int}
     */
    public function handle(
        array $query,
        ?string $basicUser,
        ?string $basicPass,
        ?string $clientIp,
        ?string $headerToken = null,
    ): array {
        try {
            // Per-IP limit first (covers token brute-force / flood before auth).
            $this->rateLimiter->hit(
                'update:ip:' . ($clientIp ?? 'unknown'),
                max(10, $this->rateLimitPerMinute * 2),
                60,
            );

            $user = $this->authenticate($query, $basicUser, $basicPass, $headerToken);

            $this->rateLimiter->hit(
                'update:user:' . (int) $user['id'],
                max(1, $this->rateLimitPerMinute),
                60,
            );
            $hostname = Hostname::normalize((string) ($query['hostname'] ?? $query['host'] ?? ''));
            if ($hostname === '') {
                throw AppError::create(
                    'update.hostname_required',
                    'Missing hostname parameter',
                    [],
                    [
                        'Call /nic/update?hostname=foo.dyn.example.com&myip=…',
                        'Or use host= instead of hostname=',
                    ],
                );
            }

            [$ipv4, $ipv6] = $this->resolveAddresses($query, $clientIp);

            $domain = $this->domains->findByHostname($hostname);
            if ($domain !== null) {
                if ((int) $domain['user_id'] !== (int) $user['id'] && $user['role'] !== 'admin') {
                    throw AppError::create(
                        'update.forbidden_domain',
                        'You are not allowed to update this domain',
                        [],
                        ['Use the update token of the account that owns the domain'],
                        403,
                    );
                }
                if (!(int) $domain['is_active']) {
                    throw AppError::create(
                        'update.domain_disabled',
                        'Domain is disabled',
                        [],
                        ['Re-enable the domain in the web UI'],
                        403,
                    );
                }

                $result = $this->domains->applyUpdate((int) $domain['id'], $ipv4, $ipv6, $clientIp);
                $status = $result['changed'] ? 'good' : 'nochg';
                $this->logUpdate($hostname, $user, $result['ipv4'], $result['ipv6'], $status, 'ok', $clientIp);

                $parts = array_filter([$result['ipv4'], $result['ipv6']]);
                $body = $status . ' ' . implode(' ', $parts) . "\n";

                $this->logger->info('Update {status} for {hostname} v4={v4} v6={v6}', [
                    'status' => $status,
                    'hostname' => $hostname,
                    'v4' => $result['ipv4'] ?? '-',
                    'v6' => $result['ipv6'] ?? '-',
                ]);

                return ['code' => $status, 'body' => $body, 'http' => 200];
            }

            // Legacy hosts table fallback
            $host = $this->hosts->findByHostname($hostname);
            if ($host === null) {
                throw AppError::create(
                    'update.no_domain',
                    'No domain matches "{hostname}"',
                    ['hostname' => $hostname],
                    [
                        'Create the domain (exact FQDN) in the web UI first',
                        'Hostname must equal the domain name, e.g. foo.dyn.example.com',
                    ],
                    404,
                );
            }
            if ((int) $host['user_id'] !== (int) $user['id'] && $user['role'] !== 'admin') {
                throw AppError::create(
                    'update.forbidden_host',
                    'You are not allowed to update this hostname',
                    [],
                    ['Use the update token of the account that owns the host'],
                    403,
                );
            }
            if (!(int) $host['is_active']) {
                throw AppError::create(
                    'update.host_disabled',
                    'Hostname is disabled',
                    [],
                    ['Re-enable the host in the web UI'],
                    403,
                );
            }

            $result = $this->hosts->applyUpdate((int) $host['id'], $ipv4, $ipv6, $clientIp);
            $status = $result['changed'] ? 'good' : 'nochg';
            $this->logUpdate($hostname, $user, $result['ipv4'], $result['ipv6'], $status, 'ok', $clientIp, (int) $host['id']);

            $parts = array_filter([$result['ipv4'], $result['ipv6']]);
            $body = $status . ' ' . implode(' ', $parts) . "\n";

            return ['code' => $status, 'body' => $body, 'http' => 200];
        } catch (AppError $e) {
            $this->logger->warning('Update failed [{code}]: {message}', [
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
            ]);
            $this->logUpdate(
                (string) ($query['hostname'] ?? $query['host'] ?? ''),
                null,
                null,
                null,
                'error',
                $e->getMessage(),
                $clientIp,
            );

            $code = match ($e->errorCode) {
                'auth.invalid_credentials', 'update.auth_required' => 'badauth',
                'update.no_domain', 'host.missing', 'domain.missing' => 'nohost',
                'security.rate_limited' => 'abuse',
                default => '911',
            };

            return [
                'code' => $code,
                'body' => $code . ' # ' . $e->getMessage() . "\n",
                'http' => $e->status >= 400 ? $e->status : 400,
            ];
        }
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     * @throws AppError
     */
    private function authenticate(
        array $query,
        ?string $basicUser,
        ?string $basicPass,
        ?string $headerToken = null,
    ): array {
        $token = (string) ($headerToken ?? '');
        if ($token === '') {
            $token = (string) ($query['token'] ?? '');
        }
        if ($token !== '') {
            $user = $this->users->findByUpdateToken($token);
            if ($user === null) {
                throw AppError::create(
                    'auth.invalid_credentials',
                    'Invalid update token',
                    [],
                    [
                        'Copy the token from Profile → Update credentials',
                        'Prefer Authorization: Bearer or X-Update-Token over ?token= when possible',
                        'Regenerate the token if it may have leaked',
                    ],
                    401,
                );
            }

            return $user;
        }

        if ($basicUser !== null && $basicPass !== null) {
            $user = $this->users->findByEmail($basicUser);
            if ($user === null) {
                throw AppError::create('auth.invalid_credentials', 'Invalid credentials', [], [], 401);
            }
            // Update token only — never the account login password (offline cracking / lockout bypass).
            $passOk = hash_equals((string) $user['update_token'], $basicPass);
            if (!$passOk || !(int) $user['is_active']) {
                throw AppError::create('auth.invalid_credentials', 'Invalid credentials', [], [], 401);
            }

            return $user;
        }

        throw AppError::create(
            'update.auth_required',
            'Authentication required',
            [],
            [
                'Pass Authorization: Bearer YOUR_UPDATE_TOKEN or X-Update-Token',
                'Or ?token=… / HTTP Basic with e-mail + update token (not login password)',
            ],
            401,
        );
    }

    /**
     * @param array<string, mixed> $query
     * @return array{0:?string,1:?string}
     * @throws AppError
     */
    private function resolveAddresses(array $query, ?string $clientIp): array
    {
        $ipv4 = isset($query['ipv4']) ? (string) $query['ipv4'] : (isset($query['myip']) ? (string) $query['myip'] : null);
        $ipv6 = isset($query['ipv6']) ? (string) $query['ipv6'] : (isset($query['myip6']) ? (string) $query['myip6'] : null);

        if ($ipv4 !== null && $ipv6 === null && $ipv4 !== '') {
            $version = Ip::detectVersion($ipv4);
            if ($version === 6) {
                $ipv6 = $ipv4;
                $ipv4 = null;
            } elseif ($version === 4) {
                // ok
            } elseif (strtolower($ipv4) === 'auto' || $ipv4 === '') {
                $ipv4 = null;
            } else {
                throw AppError::create(
                    'update.bad_ip',
                    'Invalid IP address: "{ip}"',
                    ['ip' => $ipv4],
                    [
                        'Pass a dotted IPv4 (e.g. 203.0.113.10)',
                        'Or an IPv6 address via myip6=',
                        'Omit myip to use the connecting client address',
                    ],
                );
            }
        }

        if (($ipv4 === null || $ipv4 === '') && ($ipv6 === null || $ipv6 === '')) {
            if ($clientIp !== null && Ip::isValidV4($clientIp)) {
                $ipv4 = $clientIp;
            } elseif ($clientIp !== null && Ip::isValidV6($clientIp)) {
                $ipv6 = $clientIp;
            } else {
                throw AppError::create(
                    'update.ip_required',
                    'Could not determine IP address to set',
                    [],
                    [
                        'Pass myip= / ipv4= and/or myip6= / ipv6=',
                        'Or call the endpoint without a reverse proxy that hides the client IP',
                    ],
                );
            }
        }

        if ($ipv4 !== null && $ipv4 !== '' && !Ip::isValidV4($ipv4)) {
            throw AppError::create('update.bad_ipv4', 'Invalid IPv4: "{ip}"', ['ip' => $ipv4], [
                'Example: 198.51.100.20',
            ]);
        }
        if ($ipv6 !== null && $ipv6 !== '' && !Ip::isValidV6($ipv6)) {
            throw AppError::create('update.bad_ipv6', 'Invalid IPv6: "{ip}"', ['ip' => $ipv6], [
                'Example: 2001:db8::1',
            ]);
        }

        return [$ipv4 ?: null, $ipv6 ?: null];
    }

    /**
     * @param array<string, mixed>|null $user
     */
    private function logUpdate(
        string $hostname,
        ?array $user,
        ?string $ipv4,
        ?string $ipv6,
        string $status,
        string $message,
        ?string $clientIp,
        ?int $hostId = null,
    ): void {
        $this->db->query(
            'INSERT INTO update_logs (host_id, user_id, hostname, ipv4, ipv6, status, message, client_ip)
             VALUES (:hid, :uid, :h, :v4, :v6, :s, :m, :cip)',
            [
                'hid' => $hostId,
                'uid' => $user['id'] ?? null,
                'h' => $hostname,
                'v4' => $ipv4,
                'v6' => $ipv6,
                's' => $status,
                'm' => $message,
                'cip' => $clientIp,
            ],
        );
    }
}
