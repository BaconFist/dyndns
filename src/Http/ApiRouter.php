<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Http;

use Baconfist\Dyndns\Auth\AuthService;
use Baconfist\Dyndns\Auth\TotpService;
use Baconfist\Dyndns\Dns\DelegationGuide;
use Baconfist\Dyndns\Dns\DnsPropagationChecker;
use Baconfist\Dyndns\Mail\MailService;
use Baconfist\Dyndns\Mail\MailTemplateRepository;
use Baconfist\Dyndns\Domain\AllowedPatternRepository;
use Baconfist\Dyndns\Domain\DnsRecordRepository;
use Baconfist\Dyndns\Domain\DomainRepository;
use Baconfist\Dyndns\Domain\HostRepository;
use Baconfist\Dyndns\I18n\LiveTranslator;
use Baconfist\Dyndns\I18n\TranslationCatalog;
use Baconfist\Dyndns\Settings\SettingsMeta;
use Baconfist\Dyndns\Settings\SettingsRepository;
use Baconfist\Dyndns\Statistics\StatisticsService;
use Baconfist\Dyndns\Support\AppError;
use Baconfist\Dyndns\Support\Hostname;
use Baconfist\Dyndns\Support\Ip;
use Baconfist\Dyndns\User\UserRepository;
use Psr\Http\Message\ResponseInterface;

/**
 * JSON API for the Vue UI (/api/*).
 */
final class ApiRouter
{
    private SettingsMeta $settingsMeta;

    public function __construct(
        private readonly array $config,
        private readonly AuthService $auth,
        private readonly UserRepository $users,
        private readonly DomainRepository $domains,
        private readonly HostRepository $hosts,
        private readonly DnsRecordRepository $dnsRecords,
        private readonly AllowedPatternRepository $allowedPatterns,
        private readonly SettingsRepository $settings,
        private readonly StatisticsService $stats,
        private readonly DnsPropagationChecker $dnsCheck,
        private readonly TotpService $totp,
        private readonly MailService $mail,
        private readonly MailTemplateRepository $mailTemplates,
        private readonly TranslationCatalog $translations,
        private readonly LiveTranslator $translator,
        private readonly HtmlRenderer $html,
    ) {
        $this->settingsMeta = new SettingsMeta($translator);
    }

    public function dispatch(RequestContext $ctx): ResponseInterface
    {
        $path = $ctx->path();
        $method = $ctx->method();

        try {
            return match (true) {
                $path === '/api/session' && $method === 'GET' => $this->session($ctx),
                $path === '/api/login' && $method === 'POST' => $this->login($ctx),
                $path === '/api/logout' && $method === 'POST' => $this->logout($ctx),
                $path === '/api/forgot-password' && $method === 'POST' => $this->forgotPassword($ctx),
                $path === '/api/reset-password' && $method === 'POST' => $this->resetPassword($ctx),

                $path === '/api/dashboard' && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->dashboard($ctx)),
                $path === '/api/logs' && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->logs($ctx)),
                $path === '/api/licenses' && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->licenses($ctx)),

                $path === '/api/domains' && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->listDomains($ctx)),
                $path === '/api/domains' && $method === 'POST'
                    => $this->requireAuth($ctx, fn () => $this->createDomain($ctx)),
                preg_match('#^/api/domains/(\d+)$#', $path, $m) === 1 && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->showDomain($ctx, (int) $m[1])),
                preg_match('#^/api/domains/(\d+)/ip$#', $path, $m) === 1 && $method === 'POST'
                    => $this->requireAuth($ctx, fn () => $this->updateDomainIp($ctx, (int) $m[1])),
                preg_match('#^/api/domains/(\d+)/check-status$#', $path, $m) === 1 && $method === 'POST'
                    => $this->requireAuth($ctx, fn () => $this->checkDomainStatus($ctx, (int) $m[1])),
                preg_match('#^/api/domains/(\d+)/records$#', $path, $m) === 1 && $method === 'POST'
                    => $this->requireAuth($ctx, fn () => $this->createRecord($ctx, (int) $m[1])),
                preg_match('#^/api/domains/(\d+)/records/(\d+)$#', $path, $m) === 1 && $method === 'DELETE'
                    => $this->requireAuth($ctx, fn () => $this->deleteRecord($ctx, (int) $m[1], (int) $m[2])),

                $path === '/api/patterns' && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->listPatterns($ctx)),
                $path === '/api/patterns' && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->createPattern($ctx)),
                preg_match('#^/api/patterns/(\d+)$#', $path, $m) === 1 && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->updatePattern($ctx, (int) $m[1])),
                preg_match('#^/api/patterns/(\d+)$#', $path, $m) === 1 && $method === 'DELETE'
                    => $this->requireAdmin($ctx, fn () => $this->deletePattern($ctx, (int) $m[1])),
                preg_match('#^/api/patterns/(\d+)/check-dns$#', $path, $m) === 1 && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->checkPatternDns($ctx, (int) $m[1])),
                $path === '/api/dns-server' && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->saveDnsServer($ctx)),
                $path === '/api/dns-server/detect-ips' && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->detectDnsServerIps($ctx)),

                $path === '/api/hosts' && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->json($ctx, [
                        'hosts' => [],
                        'domains' => $this->domains->allForUser((int) $ctx->user['id'], $ctx->isAdmin()),
                        'deprecated' => true,
                    ])),
                $path === '/api/hosts' && $method === 'POST'
                    => $this->requireAuth($ctx, fn () => throw AppError::create(
                        'host.deprecated',
                        'Hosts are merged into Domains — create a domain with the exact FQDN instead',
                        [],
                        ['Open Domains and create e.g. foo.dyn.example.com'],
                        410,
                    )),

                $path === '/api/users' && $method === 'GET'
                    => $this->requireAdmin($ctx, fn () => $this->json($ctx, [
                        'users' => array_map($this->publicUser(...), $this->users->all()),
                        'locales' => $this->translator->availableLocales(),
                    ])),
                $path === '/api/users' && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->createUser($ctx)),
                preg_match('#^/api/users/(\d+)$#', $path, $m) === 1 && $method === 'GET'
                    => $this->requireAdmin($ctx, fn () => $this->showUser($ctx, (int) $m[1])),
                preg_match('#^/api/users/(\d+)$#', $path, $m) === 1 && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->updateUser($ctx, (int) $m[1])),
                preg_match('#^/api/users/(\d+)$#', $path, $m) === 1 && $method === 'DELETE'
                    => $this->requireAdmin($ctx, fn () => $this->deleteUser($ctx, (int) $m[1])),

                $path === '/api/settings' && $method === 'GET'
                    => $this->requireAdmin($ctx, fn () => $this->json($ctx, [
                        'settings' => $this->settings->all(),
                        'meta' => $this->settingsMeta->all(),
                        'groups' => $this->settingsMeta->groups(),
                        'locales' => $this->translator->availableLocales(),
                    ])),
                $path === '/api/settings' && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->saveSettings($ctx)),
                $path === '/api/settings/test-mail' && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->testMail($ctx)),
                $path === '/api/settings/mail-templates' && $method === 'GET'
                    => $this->requireAdmin($ctx, fn () => $this->mailTemplates($ctx)),
                $path === '/api/settings/mail-templates' && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->saveMailTemplates($ctx)),
                $path === '/api/settings/translations' && $method === 'GET'
                    => $this->requireAdmin($ctx, fn () => $this->translations($ctx)),
                $path === '/api/settings/translations' && $method === 'POST'
                    => $this->requireAdmin($ctx, fn () => $this->saveTranslation($ctx)),
                preg_match('#^/api/settings/translations/([a-z0-9\-]+)$#', $path, $m) === 1 && $method === 'GET'
                    => $this->requireAdmin($ctx, fn () => $this->translationContents($ctx, $m[1])),
                preg_match('#^/api/settings/translations/([a-z0-9\-]+)$#', $path, $m) === 1 && $method === 'DELETE'
                    => $this->requireAdmin($ctx, fn () => $this->deleteTranslation($ctx, $m[1])),

                $path === '/api/docs' && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->docsIndex($ctx)),
                preg_match('#^/api/docs/([a-z0-9\-]+)$#', $path, $m) === 1 && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->docsShow($ctx, $m[1])),

                $path === '/api/profile' && $method === 'GET'
                    => $this->requireAuth($ctx, fn () => $this->showProfile($ctx)),
                $path === '/api/profile' && $method === 'POST'
                    => $this->requireAuth($ctx, fn () => $this->saveProfile($ctx)),
                $path === '/api/profile/token' && $method === 'POST'
                    => $this->requireAuth($ctx, fn () => $this->regenProfileToken($ctx)),
                $path === '/api/profile/2fa' && $method === 'POST'
                    => $this->requireAuth($ctx, fn () => $this->profile2fa($ctx)),

                default => $this->jsonError(AppError::create('http.not_found', 'Not found', [], [], 404), $ctx),
            };
        } catch (AppError $e) {
            return $this->jsonError($e, $ctx);
        }
    }

    private function session(RequestContext $ctx): ResponseInterface
    {
        $locales = $this->translator->availableLocales();
        if ($ctx->user === null) {
            $csrf = $ctx->cookie('dyndns_csrf') ?: bin2hex(random_bytes(16));

            return $this->html->json(
                [
                    'authenticated' => false,
                    'user' => null,
                    'csrf' => $csrf,
                    'app_name' => $this->settings->get('app.name', $this->config['app']['name']),
                    'available_locales' => $locales,
                ],
                200,
                [
                    'Set-Cookie' => $this->html->csrfCookie($csrf),
                ],
            );
        }

        $this->ensureCsrf($ctx);

        return $this->json($ctx, [
            'authenticated' => true,
            'user' => $this->publicUser($ctx->user),
            'csrf' => $ctx->session['data']['csrf'],
            'app_name' => $this->settings->get('app.name', $this->config['app']['name']),
            'available_locales' => $locales,
        ]);
    }

    private function login(RequestContext $ctx): ResponseInterface
    {
        $body = $ctx->body();
        $pending = (string) ($body['pending_token'] ?? '');
        if ($pending !== '') {
            $result = $this->auth->completeTotpLogin(
                $pending,
                (string) ($body['totp'] ?? ''),
                $ctx->clientIp(),
            );
        } else {
            $result = $this->auth->attemptLogin(
                (string) ($body['email'] ?? ''),
                (string) ($body['password'] ?? ''),
                $ctx->clientIp(),
            );
        }

        if ($result['status'] === 'totp_required') {
            return $this->json($ctx, [
                'status' => 'totp_required',
                'pending_token' => $result['pending_token'],
                'email' => $result['email'] ?? null,
                'csrf' => $ctx->cookie('dyndns_csrf') ?: '',
            ]);
        }

        $sessionId = (string) $result['session_id'];
        $session = $this->auth->sessions()->load($sessionId);
        if ($session !== null) {
            $session['data']['csrf'] = bin2hex(random_bytes(16));
            $this->auth->sessions()->save($sessionId, $session['data']);
        }

        return $this->html->json(
            [
                'status' => 'ok',
                'csrf' => $session['data']['csrf'] ?? '',
                'user' => $this->publicUser($result['user'] ?? []),
                'available_locales' => $this->translator->availableLocales(),
            ],
            200,
            ['Set-Cookie' => $this->html->buildSessionCookie($sessionId)],
        );
    }

    private function logout(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        if ($ctx->sessionId) {
            $this->auth->logout($ctx->sessionId);
        }

        return $this->html->json(['ok' => true], 200, [
            'Set-Cookie' => 'dyndns_session=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0'
                . (!empty($this->config['app']['secure_cookies']) ? '; Secure' : ''),
        ]);
    }

    private function forgotPassword(RequestContext $ctx): ResponseInterface
    {
        $body = $ctx->body();
        $this->auth->requestPasswordReset((string) ($body['email'] ?? ''), $ctx->clientIp());

        return $this->json($ctx, [
            'ok' => true,
            'message' => $this->translator->trans('auth.forgot_sent'),
        ]);
    }

    private function resetPassword(RequestContext $ctx): ResponseInterface
    {
        $body = $ctx->body();
        $this->auth->resetPassword(
            (string) ($body['token'] ?? ''),
            (string) ($body['password'] ?? ''),
        );

        return $this->json($ctx, [
            'ok' => true,
            'message' => $this->translator->trans('auth.reset_ok'),
        ]);
    }

    private function dashboard(RequestContext $ctx): ResponseInterface
    {
        $data = $this->stats->dashboard((int) $ctx->user['id'], $ctx->isAdmin());
        $status = $this->buildDomainStatusOverview((int) $ctx->user['id'], $ctx->isAdmin());
        $data['domain_status'] = $status['rows'];
        $data['zones'] = $status['zones'];
        $data['dns_problems'] = $status['dns_problems'];
        $data['ns_problems'] = $status['ns_problems'];

        return $this->json($ctx, $data);
    }

    private function logs(RequestContext $ctx): ResponseInterface
    {
        $query = $ctx->query();
        $search = (string) ($query['search'] ?? '');
        $kind = (string) ($query['kind'] ?? 'updates');
        if ($kind === 'system') {
            if (!$ctx->isAdmin()) {
                throw AppError::create('auth.forbidden', 'Admin only', [], [], 403);
            }
            $level = (string) ($query['level'] ?? $query['status'] ?? '');
            $logs = $this->stats->systemLogs($search, $level);

            return $this->json($ctx, [
                'kind' => 'system',
                'logs' => $logs,
                'levels' => $this->stats->availableSystemLevels(),
                'search' => $search,
                'level' => $level,
            ]);
        }

        $status = (string) ($query['status'] ?? '');
        $logs = $this->stats->updateLogs((int) $ctx->user['id'], $ctx->isAdmin(), $search, $status);

        return $this->json($ctx, [
            'kind' => 'updates',
            'logs' => $logs,
            'statuses' => $this->stats->availableLogStatuses((int) $ctx->user['id'], $ctx->isAdmin()),
            'search' => $search,
            'status' => $status,
        ]);
    }

    private function licenses(RequestContext $ctx): ResponseInterface
    {
        $basePath = dirname(__DIR__, 2);
        $composerLock = $basePath . '/composer.lock';
        $frontendPackage = $basePath . '/frontend/package.json';
        $npmSnapshot = $basePath . '/resources/licenses/npm.json';

        $backend = [];
        if (is_file($composerLock)) {
            $lock = json_decode((string) file_get_contents($composerLock), true);
            foreach (array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []) as $pkg) {
                $name = (string) ($pkg['name'] ?? '');
                $backend[] = [
                    'name' => $name,
                    'version' => (string) ($pkg['version'] ?? ''),
                    'license' => $this->packageLicense($pkg),
                    'description' => (string) ($pkg['description'] ?? ''),
                    'project_url' => $this->packageProjectUrl($pkg, 'https://packagist.org/packages/' . $name),
                    'source' => 'composer',
                ];
            }
        }

        $frontend = [];
        if (is_file($npmSnapshot)) {
            $snapshot = json_decode((string) file_get_contents($npmSnapshot), true);
            if (is_array($snapshot)) {
                foreach ($snapshot as $pkg) {
                    if (!is_array($pkg) || ($pkg['name'] ?? '') === '') {
                        continue;
                    }
                    $name = (string) $pkg['name'];
                    $frontend[] = [
                        'name' => $name,
                        'version' => (string) ($pkg['version'] ?? ''),
                        'license' => $this->packageLicense($pkg),
                        'description' => (string) ($pkg['description'] ?? ''),
                        'project_url' => $this->packageProjectUrl($pkg, 'https://www.npmjs.com/package/' . $name),
                        'source' => 'npm',
                    ];
                }
            }
        } elseif (is_file($frontendPackage)) {
            $package = json_decode((string) file_get_contents($frontendPackage), true);
            $deps = array_merge($package['dependencies'] ?? [], $package['devDependencies'] ?? []);
            foreach ($deps as $name => $constraint) {
                $frontend[] = [
                    'name' => (string) $name,
                    'version' => (string) $constraint,
                    'license' => '',
                    'description' => '',
                    'project_url' => 'https://www.npmjs.com/package/' . $name,
                    'source' => 'npm',
                ];
            }
        }

        usort($backend, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        usort($frontend, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $this->json($ctx, [
            'backend' => $backend,
            'frontend' => $frontend,
        ]);
    }

    /**
     * @param array<string, mixed> $pkg
     */
    private function packageLicense(array $pkg): string
    {
        $value = $pkg['license'] ?? $pkg['licenses'] ?? '';
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                if (is_string($item) && $item !== '') {
                    $parts[] = $item;
                } elseif (is_array($item) && ($item['type'] ?? '') !== '') {
                    $parts[] = (string) $item['type'];
                }
            }

            return implode(', ', $parts);
        }

        return trim((string) $value);
    }

    /**
     * @param array<string, mixed> $pkg
     */
    private function packageProjectUrl(array $pkg, string $fallback = ''): string
    {
        $candidates = [
            $pkg['project_url'] ?? '',
            $pkg['homepage'] ?? '',
        ];
        $repository = $pkg['repository'] ?? null;
        if (is_string($repository)) {
            $candidates[] = $repository;
        } elseif (is_array($repository)) {
            $candidates[] = $repository['url'] ?? '';
        }
        $source = $pkg['source'] ?? null;
        if (is_array($source)) {
            $candidates[] = $source['url'] ?? '';
        }
        $candidates[] = $fallback;

        foreach ($candidates as $candidate) {
            $url = $this->normalizeProjectUrl((string) $candidate);
            if ($url !== '') {
                return $url;
            }
        }

        return '';
    }

    private function normalizeProjectUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $url = preg_replace('#^git\+#i', '', $url) ?? $url;
        if (preg_match('#^git@([^:]+):(.+)$#', $url, $m) === 1) {
            $url = 'https://' . $m[1] . '/' . $m[2];
        }
        $url = preg_replace('#^ssh://git@#i', 'https://', $url) ?? $url;
        $url = preg_replace('#^git://#i', 'https://', $url) ?? $url;
        $url = preg_replace('#\.git$#i', '', $url) ?? $url;
        if (preg_match('#^https?://#i', $url) !== 1) {
            return '';
        }

        return $url;
    }

    /**
     * Live DNS + NS health for the dashboard table.
     *
     * @return array{
     *   rows:list<array<string,mixed>>,
     *   zones:int,
     *   dns_problems:int,
     *   ns_problems:int
     * }
     */
    private function buildDomainStatusOverview(int $userId, bool $isAdmin): array
    {
        $domains = $this->domains->allForUser($userId, $isAdmin);
        $nsHostname = (string) $this->settings->get('dns.nameserver_hostname', '');
        $ttl = $this->settings->getInt('dns.ttl', 60);
        $publicV4 = (string) $this->settings->get('dns.public_ip', '');
        $publicV6 = (string) $this->settings->get('dns.public_ipv6', '');
        $guideBuilder = new DelegationGuide();

        /** @var array<string, array{ok:bool,problems:list<array<string,mixed>>,zone:string}> $nsByZone */
        $nsByZone = [];
        $rows = [];
        $dnsProblemCount = 0;
        $nsProblemCount = 0;

        foreach ($domains as $domain) {
            $hostname = (string) $domain['pattern'];
            $matched = $this->allowedPatterns->findMatching($hostname);
            $patternRow = $matched ?? ['pattern' => $hostname];
            $zone = Hostname::zoneFromPattern((string) $patternRow['pattern']);

            if (!isset($nsByZone[$zone])) {
                $guide = $guideBuilder->forAllowedPattern(
                    $patternRow,
                    $nsHostname,
                    $ttl,
                    $publicV4,
                    $publicV6,
                );
                $nsByZone[$zone] = $this->summarizeNsCheck($guide);
            }
            $ns = $nsByZone[$zone];

            $dnsCheck = $this->dnsCheck->checkDomainRecords(
                $domain,
                $this->dnsRecords->forDomain((int) $domain['id']),
            );
            $dnsProblems = $this->summarizeDnsProblems($domain, $dnsCheck);
            $dnsOk = $dnsProblems === [];
            if (!$dnsOk) {
                $dnsProblemCount += count($dnsProblems);
            }
            if (!$ns['ok']) {
                $nsProblemCount += count($ns['problems']);
            }

            $rows[] = [
                'id' => (int) $domain['id'],
                'domain' => $hostname,
                'zone' => $zone,
                'ipv4' => $domain['ipv4'] ?? null,
                'ipv6' => $domain['ipv6'] ?? null,
                'last_update_at' => $domain['last_update_at'] ?? null,
                'dns_ok' => $dnsOk,
                'ns_ok' => $ns['ok'],
                'dns_problems' => $dnsProblems,
                'ns_problems' => $ns['problems'],
                'has_issue' => !$dnsOk || !$ns['ok'],
            ];
        }

        return [
            'rows' => $rows,
            'zones' => count($nsByZone),
            'dns_problems' => $dnsProblemCount,
            'ns_problems' => $nsProblemCount,
        ];
    }

    /**
     * @param array<string, mixed> $guide
     * @return array{ok:bool,problems:list<array<string,mixed>>,zone:string}
     */
    private function summarizeNsCheck(array $guide): array
    {
        $zone = (string) ($guide['zone'] ?? '');
        if (($guide['nameserver'] ?? '') === '') {
            return [
                'ok' => false,
                'zone' => $zone,
                'problems' => [['code' => 'ns_not_configured']],
            ];
        }

        $checkable = $guide;
        $checkable['records'] = array_values(array_filter(
            $guide['records'] ?? [],
            static fn (array $r): bool => !empty($r['checkable']) && ($r['expected'] ?? '') !== '',
        ));
        $result = $this->dnsCheck->checkDomain($checkable);
        if (empty($result['ran'])) {
            return [
                'ok' => false,
                'zone' => $zone,
                'problems' => [['code' => 'not_checked']],
            ];
        }

        $problems = [];
        $seenKeys = [];
        foreach ($result['records'] as $record) {
            if (!empty($record['ok'])) {
                continue;
            }
            $expected = (string) ($record['expected'] ?? $record['value'] ?? '');
            $got = $record['seen'] ?? [];
            $status = (string) ($record['status'] ?? 'missing');
            $code = match ($status) {
                'mismatch', 'partial' => 'mismatch',
                'error' => 'query_failed',
                default => 'missing',
            };
            $key = $code . '|' . strtoupper((string) ($record['type'] ?? 'NS')) . '|' . $expected;
            if (isset($seenKeys[$key])) {
                continue;
            }
            $seenKeys[$key] = true;
            $error = null;
            foreach ($record['details'] ?? [] as $detail) {
                if (!empty($detail['error'])) {
                    $error = (string) $detail['error'];
                    break;
                }
            }
            $problems[] = [
                'code' => $code,
                'type' => strtoupper((string) ($record['type'] ?? 'NS')),
                'zone' => $zone,
                'expected' => rtrim($expected, '.'),
                'seen' => $got === [] ? '' : implode(', ', array_map(
                    static fn (string $s): string => rtrim($s, '.'),
                    $got,
                )),
                'error' => $error,
            ];
        }

        return [
            'ok' => $problems === [] && !empty($result['all_ok']),
            'zone' => $zone,
            'problems' => $problems,
        ];
    }

    /**
     * @param array<string, mixed> $domain
     * @param array<string, mixed> $check
     * @return list<array<string, mixed>>
     */
    private function summarizeDnsProblems(array $domain, array $check): array
    {
        $hasIp = (isset($domain['ipv4']) && $domain['ipv4'] !== '' && $domain['ipv4'] !== null)
            || (isset($domain['ipv6']) && $domain['ipv6'] !== '' && $domain['ipv6'] !== null);
        if (!$hasIp) {
            return [['code' => 'no_ip']];
        }
        if (empty($check['ran'])) {
            return [['code' => 'not_checked']];
        }

        $problems = [];
        $seenKeys = [];
        foreach ($check['rows'] ?? [] as $row) {
            if (!empty($row['ok'])) {
                continue;
            }
            $type = (string) ($row['type'] ?? '');
            $expected = (string) ($row['expected'] ?? '');
            $got = $row['seen'] ?? [];
            if (!empty($row['error'])) {
                $code = 'query_failed';
            } elseif ($got === []) {
                $code = 'missing';
            } else {
                $code = 'mismatch';
            }
            $key = $code . '|' . $type . '|' . $expected;
            if (isset($seenKeys[$key])) {
                continue;
            }
            $seenKeys[$key] = true;
            $problems[] = [
                'code' => $code,
                'type' => $type,
                'name' => (string) ($row['name'] ?? ''),
                'expected' => $expected,
                'seen' => $got === [] ? '' : implode(', ', $got),
                'resolver' => (string) ($row['resolver'] ?? ''),
                'error' => isset($row['error']) ? (string) $row['error'] : null,
            ];
        }

        return $problems;
    }

    private function listDomains(RequestContext $ctx): ResponseInterface
    {
        $patterns = $this->allowedPatterns->all(!$ctx->isAdmin());
        $payload = [
            'domains' => $this->domains->allForUser((int) $ctx->user['id'], $ctx->isAdmin()),
            'allowed_patterns' => $patterns,
        ];
        if ($ctx->isAdmin()) {
            $payload['pattern_guides'] = $this->patternGuides($patterns);
            $payload['dns_server'] = $this->dnsServerSettings();
        }

        return $this->json($ctx, $payload);
    }

    private function listPatterns(RequestContext $ctx): ResponseInterface
    {
        $patterns = $this->allowedPatterns->all(!$ctx->isAdmin());
        $payload = ['patterns' => $patterns];
        if ($ctx->isAdmin()) {
            $payload['pattern_guides'] = $this->patternGuides($patterns);
            $payload['dns_server'] = $this->dnsServerSettings();
        }

        return $this->json($ctx, $payload);
    }

    /**
     * @param list<array<string, mixed>> $patterns
     * @return list<array<string, mixed>>
     */
    private function patternGuides(array $patterns): array
    {
        $guide = new DelegationGuide();
        $ns = (string) $this->settings->get('dns.nameserver_hostname', '');
        $ttl = $this->settings->getInt('dns.ttl', 60);
        $v4 = (string) $this->settings->get('dns.public_ip', '');
        $v6 = (string) $this->settings->get('dns.public_ipv6', '');
        $out = [];
        foreach ($patterns as $pattern) {
            $out[] = $guide->forAllowedPattern($pattern, $ns, $ttl, $v4, $v6);
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private function dnsServerSettings(): array
    {
        return [
            'nameserver_hostname' => (string) $this->settings->get('dns.nameserver_hostname', ''),
            'public_ip' => (string) $this->settings->get('dns.public_ip', ''),
            'public_ipv6' => (string) $this->settings->get('dns.public_ipv6', ''),
        ];
    }

    private function createDomain(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $body = $ctx->body();
        $name = (string) ($body['name'] ?? $body['pattern'] ?? '');
        $domain = $this->domains->create(
            (int) $ctx->user['id'],
            $name,
            (string) ($body['description'] ?? ''),
        );

        return $this->json($ctx, ['domain' => $domain], 201);
    }

    private function showDomain(RequestContext $ctx, int $id): ResponseInterface
    {
        $domain = $this->requireDomainAccess($ctx, $id);
        $owner = $this->users->findById((int) $domain['user_id']);
        $update = $this->buildUpdateUrls($domain, $owner);
        $matched = $this->allowedPatterns->findMatching((string) $domain['pattern']);

        return $this->json($ctx, [
            'domain' => $domain,
            'zone' => Hostname::zoneFromPattern((string) $domain['pattern']),
            'allowed_pattern' => $matched['pattern'] ?? null,
            'zone_records' => $this->dnsRecords->forDomain($id),
            'update' => $update,
            'record_types' => DnsRecordRepository::TYPES,
            'is_admin' => $ctx->isAdmin(),
        ]);
    }

    /**
     * @param array<string, mixed> $domain
     * @param array<string, mixed>|null $owner
     * @return array<string, mixed>
     */
    private function buildUpdateUrls(array $domain, ?array $owner): array
    {
        $base = rtrim((string) $this->config['app']['url'], '/');
        $hostname = (string) $domain['pattern'];
        $token = (string) ($owner['update_token'] ?? '');
        $email = (string) ($owner['email'] ?? '');
        $tokenParam = $token !== '' ? $token : '<update_token>';
        // One template for DynDNS clients: placeholders for IPv4/IPv6; omit myip/myip6 to use the connecting IP.
        $url = $base . '/nic/update?' . http_build_query([
            'hostname' => $hostname,
            'myip' => '<ipv4>',
            'myip6' => '<ipv6>',
            'token' => $tokenParam,
        ], '', '&', PHP_QUERY_RFC3986);
        // Keep readable placeholders (http_build_query would encode < >)
        $url = str_replace(['%3Civp4%3E', '%3Civp6%3E', '%3Cipv4%3E', '%3Cipv6%3E'], ['<ipv4>', '<ipv6>', '<ipv4>', '<ipv6>'], $url);

        return [
            'endpoint' => $base . '/nic/update',
            'hostname' => $hostname,
            'url' => $url,
            'domain' => $hostname,
            'username' => $email !== '' ? $email : '<email>',
            'password' => $tokenParam,
        ];
    }

    private function updateDomainIp(RequestContext $ctx, int $id): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $domain = $this->requireDomainAccess($ctx, $id);
        $body = $ctx->body();
        if (!array_key_exists('ipv4', $body) && !array_key_exists('ipv6', $body)) {
            throw AppError::create(
                'domain.ip_required',
                'Provide ipv4 and/or ipv6 (empty string clears that family)',
                [],
                ['IPv6-only / DS-Lite: set ipv6 and send ipv4 as ""'],
                422,
            );
        }
        // Empty string clears; omitted key = leave unchanged.
        $ipv4 = array_key_exists('ipv4', $body) ? trim((string) $body['ipv4']) : null;
        $ipv6 = array_key_exists('ipv6', $body) ? trim((string) $body['ipv6']) : null;
        $result = $this->domains->applyUpdate((int) $domain['id'], $ipv4, $ipv6, $ctx->clientIp());

        return $this->json($ctx, [
            'domain' => $result['domain'],
            'changed' => $result['changed'],
            'warnings' => $result['warnings'] ?? [],
        ]);
    }

    private function checkDomainStatus(RequestContext $ctx, int $id): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $domain = $this->requireDomainAccess($ctx, $id);
        $check = $this->dnsCheck->checkDomainRecords(
            $domain,
            $this->dnsRecords->forDomain($id),
        );

        return $this->json($ctx, [
            'status_check' => $check,
            'all_ok' => $check['all_ok'] ?? false,
        ]);
    }

    private function createPattern(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $body = $ctx->body();
        $pattern = $this->allowedPatterns->create(
            (string) ($body['pattern'] ?? ''),
            (string) ($body['description'] ?? ''),
        );

        return $this->json($ctx, ['pattern' => $pattern], 201);
    }

    private function updatePattern(RequestContext $ctx, int $id): ResponseInterface
    {
        $this->requireCsrf($ctx);
        if ($this->allowedPatterns->findById($id) === null) {
            throw AppError::create('pattern.missing', 'Pattern not found', [], [], 404);
        }
        $body = $ctx->body();
        $this->allowedPatterns->update(
            $id,
            (string) ($body['description'] ?? ''),
            !array_key_exists('is_active', $body) || !empty($body['is_active']),
        );

        return $this->json($ctx, ['pattern' => $this->allowedPatterns->findById($id)]);
    }

    private function deletePattern(RequestContext $ctx, int $id): ResponseInterface
    {
        $this->requireCsrf($ctx);
        if ($this->allowedPatterns->findById($id) === null) {
            throw AppError::create('pattern.missing', 'Pattern not found', [], [], 404);
        }
        $this->allowedPatterns->delete($id);

        return $this->json($ctx, ['ok' => true]);
    }

    private function saveDnsServer(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $body = $ctx->body();
        $ns = trim((string) ($body['nameserver_hostname'] ?? ''));
        if ($ns === '' || !Hostname::isValidHostname($ns)) {
            throw AppError::create(
                'dns.bad_nameserver',
                'Nameserver FQDN is required',
                [],
                ['Enter the hostname of this DynDNS server, e.g. ns1.example.com'],
                422,
            );
        }

        $warnings = [];
        if (Ip::isExampleHostname($ns)) {
            $warnings[] = 'This FQDN looks like a documentation name — use the real hostname of this server.';
        }

        $detected = Ip::detectPublicAddresses();
        $ip = (string) ($detected['ipv4'] ?? '');
        $ip6 = (string) ($detected['ipv6'] ?? '');
        foreach ($detected['errors'] as $detectError) {
            $warnings[] = $detectError;
        }
        if ($ip === '' && $ip6 === '') {
            $warnings[] = 'Could not detect public IPs automatically — set them manually if your registrar needs an A/AAAA for the nameserver host.';
        }

        $this->settings->set('dns.nameserver_hostname', $ns);
        $this->settings->set('dns.public_ip', $ip);
        $this->settings->set('dns.public_ipv6', $ip6);

        $patterns = $this->allowedPatterns->all(false);

        return $this->json($ctx, [
            'patterns' => $patterns,
            'pattern_guides' => $this->patternGuides($patterns),
            'dns_server' => $this->dnsServerSettings(),
            'warnings' => $warnings,
        ]);
    }

    private function detectDnsServerIps(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $detected = Ip::detectPublicAddresses();

        return $this->json($ctx, [
            'ipv4' => $detected['ipv4'],
            'ipv6' => $detected['ipv6'],
            'errors' => $detected['errors'],
        ]);
    }

    private function checkPatternDns(RequestContext $ctx, int $id): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $pattern = $this->allowedPatterns->findById($id);
        if ($pattern === null) {
            throw AppError::create('pattern.missing', 'Pattern not found', [], [], 404);
        }
        $guide = (new DelegationGuide())->forAllowedPattern(
            $pattern,
            (string) $this->settings->get('dns.nameserver_hostname', ''),
            $this->settings->getInt('dns.ttl', 60),
            (string) $this->settings->get('dns.public_ip', ''),
            (string) $this->settings->get('dns.public_ipv6', ''),
        );
        $checkable = $guide;
        $checkable['records'] = array_values(array_filter(
            $guide['records'],
            static fn (array $r): bool => !empty($r['checkable']) && $r['expected'] !== '',
        ));
        $result = $this->dnsCheck->checkDomain($checkable);
        $byId = [];
        foreach ($result['records'] as $row) {
            $byId[$row['id']] = $row;
        }
        $result['by_id'] = $byId;

        return $this->json($ctx, [
            'guide' => $guide,
            'dns_check' => $result,
            'all_ok' => $result['all_ok'] ?? false,
        ]);
    }

    private function createRecord(RequestContext $ctx, int $id): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $domain = $this->requireDomainAccess($ctx, $id);
        $zone = Hostname::zoneFromPattern((string) $domain['pattern']);
        $body = $ctx->body();
        $record = $this->dnsRecords->create(
            $id,
            $zone,
            (string) ($body['name'] ?? '@'),
            (string) ($body['type'] ?? 'TXT'),
            (string) ($body['content'] ?? ''),
            isset($body['priority']) && $body['priority'] !== '' && $body['priority'] !== null
                ? (int) $body['priority']
                : null,
            (int) ($body['ttl'] ?? 300),
        );

        return $this->json($ctx, ['record' => $record], 201);
    }

    private function deleteRecord(RequestContext $ctx, int $domainId, int $recordId): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $this->requireDomainAccess($ctx, $domainId);
        $record = $this->dnsRecords->findById($recordId);
        if ($record === null || (int) $record['domain_id'] !== $domainId) {
            throw AppError::create('dns.record_missing', 'DNS record not found', [], [], 404);
        }
        $this->dnsRecords->delete($recordId);

        return $this->json($ctx, ['ok' => true]);
    }

    private function showUser(RequestContext $ctx, int $id): ResponseInterface
    {
        $user = $this->users->findById($id);
        if ($user === null) {
            throw AppError::create('user.missing', 'User not found', [], [], 404);
        }

        return $this->json($ctx, [
            'user' => $this->publicUser($user) + [
                'is_active' => (int) $user['is_active'] === 1,
                'totp_enabled' => (int) ($user['totp_enabled'] ?? 0) === 1,
            ],
            'locales' => $this->translator->availableLocales(),
        ]);
    }

    private function createUser(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $body = $ctx->body();
        $email = trim((string) ($body['email'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw AppError::create('user.bad_email', 'Valid e-mail required', [], [], 422);
        }
        if (strlen($password) < 8) {
            throw AppError::create('auth.password_short', 'Password must be at least 8 characters', [], [], 422);
        }
        if ($this->users->findByEmail($email) !== null) {
            throw AppError::create('user.duplicate', 'A user with this e-mail already exists', [], [], 409);
        }
        $user = $this->users->create([
            'email' => $email,
            'password' => $password,
            'display_name' => (string) ($body['display_name'] ?? ''),
            'role' => $this->normalizeRole((string) ($body['role'] ?? 'user')),
            'locale' => (string) ($body['locale'] ?? 'en'),
        ]);

        return $this->json($ctx, ['user' => $this->publicUser($user)], 201);
    }

    private function updateUser(RequestContext $ctx, int $id): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $user = $this->users->findById($id);
        if ($user === null) {
            throw AppError::create('user.missing', 'User not found', [], [], 404);
        }
        $body = $ctx->body();
        $this->users->update($id, [
            'email' => (string) ($body['email'] ?? $user['email']),
            'display_name' => (string) ($body['display_name'] ?? ''),
            'role' => $this->normalizeRole((string) ($body['role'] ?? 'user')),
            'locale' => (string) ($body['locale'] ?? 'en'),
            'is_active' => !empty($body['is_active']),
            'failed_logins' => 0,
            'locked_until' => null,
        ]);
        $password = (string) ($body['password'] ?? '');
        if ($password !== '') {
            if (strlen($password) < 8) {
                throw AppError::create('auth.password_short', 'Password must be at least 8 characters', [], [], 422);
            }
            $this->users->setPassword($id, $password);
        }

        return $this->showUser($ctx, $id);
    }

    private function deleteUser(RequestContext $ctx, int $id): ResponseInterface
    {
        $this->requireCsrf($ctx);
        if ($id === (int) $ctx->user['id']) {
            throw AppError::create('user.self_delete', 'You cannot delete your own account', [], [], 422);
        }
        $this->users->delete($id);

        return $this->json($ctx, ['ok' => true]);
    }

    private function showProfile(RequestContext $ctx): ResponseInterface
    {
        $user = $this->users->findById((int) $ctx->user['id']);
        if ($user === null) {
            throw AppError::create('user.missing', 'User not found', [], [], 404);
        }
        $pending = $ctx->session['data']['totp_pending'] ?? null;
        $qr = null;
        if (is_string($pending) && $pending !== '') {
            $qr = $this->totp->getQrDataUri((string) $user['email'], $pending);
        }

        return $this->json($ctx, [
            'profile' => [
                'id' => (int) $user['id'],
                'email' => (string) $user['email'],
                'display_name' => (string) ($user['display_name'] ?? ''),
                'locale' => (string) ($user['locale'] ?? 'en'),
                'role' => (string) ($user['role'] ?? 'user'),
                'update_token' => (string) ($user['update_token'] ?? ''),
                'totp_enabled' => (int) ($user['totp_enabled'] ?? 0) === 1,
            ],
            'update_url' => rtrim((string) $this->config['app']['url'], '/') . '/nic/update',
            'totp_pending' => is_string($pending) ? $pending : null,
            'totp_qr' => $qr,
            'locales' => $this->translator->availableLocales(),
        ]);
    }

    private function saveProfile(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $uid = (int) $ctx->user['id'];
        $body = $ctx->body();
        $this->users->update($uid, [
            'display_name' => (string) ($body['display_name'] ?? ''),
            'locale' => (string) ($body['locale'] ?? 'en'),
        ]);
        $password = (string) ($body['password'] ?? '');
        if ($password !== '') {
            if (strlen($password) < 8) {
                throw AppError::create('auth.password_short', 'Password must be at least 8 characters', [], [], 422);
            }
            $this->users->setPassword($uid, $password);
        }

        return $this->showProfile($ctx);
    }

    private function regenProfileToken(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $this->users->regenerateUpdateToken((int) $ctx->user['id']);

        return $this->showProfile($ctx);
    }

    private function profile2fa(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        if ($ctx->sessionId === null || $ctx->session === null) {
            throw AppError::create('auth.required', 'Authentication required', [], [], 401);
        }
        $body = $ctx->body();
        $action = (string) ($body['action'] ?? '');
        $uid = (int) $ctx->user['id'];
        $user = $this->users->findById($uid);
        if ($user === null) {
            throw AppError::create('user.missing', 'User not found', [], [], 404);
        }

        if ($action === 'start') {
            $secret = $this->totp->createSecret();
            $ctx->session['data']['totp_pending'] = $secret;
            $this->auth->sessions()->save($ctx->sessionId, $ctx->session['data']);
        } elseif ($action === 'confirm') {
            $this->auth->rateLimitTotpSetup($uid, $ctx->clientIp());
            $secret = $ctx->session['data']['totp_pending'] ?? null;
            if (!is_string($secret) || $secret === '' || !$this->totp->verify($secret, (string) ($body['code'] ?? ''))) {
                throw AppError::create('auth.totp_invalid', 'Invalid two-factor authentication code', [], [
                    'Scan the QR code again if needed',
                    'Enter the current 6-digit code',
                ], 422);
            }
            $this->users->update($uid, [
                'totp_secret' => $secret,
                'totp_enabled' => true,
            ]);
            unset($ctx->session['data']['totp_pending']);
            $this->auth->sessions()->save($ctx->sessionId, $ctx->session['data']);
        } elseif ($action === 'disable') {
            $this->auth->rateLimitTotpSetup($uid, $ctx->clientIp());
            if (!$this->totp->verify((string) $user['totp_secret'], (string) ($body['code'] ?? ''))) {
                throw AppError::create('auth.totp_invalid', 'Invalid two-factor authentication code', [], [
                    'Enter a valid code from your authenticator app to disable 2FA',
                ], 422);
            }
            $this->users->update($uid, [
                'totp_secret' => null,
                'totp_enabled' => false,
            ]);
        } elseif ($action === 'cancel') {
            unset($ctx->session['data']['totp_pending']);
            $this->auth->sessions()->save($ctx->sessionId, $ctx->session['data']);
        } else {
            throw AppError::create('profile.2fa_bad_action', 'Unknown 2FA action', [], [], 422);
        }

        return $this->showProfile($ctx);
    }

    private function testMail(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $body = $ctx->body();
        $to = trim((string) ($body['to'] ?? $ctx->user['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw AppError::create('mail.bad_to', 'Valid recipient e-mail required', [], [], 422);
        }
        $this->mail->sendTest($to);

        return $this->json($ctx, [
            'ok' => true,
            'to' => $to,
            'message' => 'Test e-mail sent',
        ]);
    }

    private function saveSettings(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $body = $ctx->body();
        $incoming = is_array($body['settings'] ?? null) ? $body['settings'] : $body;
        $allowed = $this->settingsMeta->keys();
        $values = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $incoming)) {
                continue;
            }
            $meta = $this->settingsMeta->all()[$key];
            if ($meta['type'] === 'checkbox') {
                $values[$key] = (!empty($incoming[$key]) && $incoming[$key] !== '0' && $incoming[$key] !== false) ? '1' : '0';
            } else {
                $values[$key] = (string) $incoming[$key];
            }
        }
        // Checkboxes omitted from JSON stay unchecked when client sends full form object
        foreach ($allowed as $key) {
            $meta = $this->settingsMeta->all()[$key];
            if ($meta['type'] === 'checkbox' && is_array($body['settings'] ?? null) && !array_key_exists($key, $incoming)) {
                $values[$key] = '0';
            }
        }
        if ($values !== []) {
            $this->settings->setMany($values);
        }

        return $this->json($ctx, [
            'settings' => $this->settings->all(),
            'meta' => $this->settingsMeta->all(),
            'groups' => $this->settingsMeta->groups(),
            'locales' => $this->translator->availableLocales(),
        ]);
    }

    private function mailTemplates(RequestContext $ctx): ResponseInterface
    {
        $templates = [];
        foreach (MailTemplateRepository::TEMPLATES as $key => $meta) {
            $labelKey = 'mail_templates.label_' . $key;
            $label = $this->translator->trans($labelKey);
            if ($label === $labelKey) {
                $label = $meta['label'];
            }
            $templates[$key] = $meta + $this->mailTemplates->get($key) + ['label' => $label];
        }

        return $this->json($ctx, ['templates' => $templates]);
    }

    private function saveMailTemplates(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $body = $ctx->body();
        $templates = is_array($body['templates'] ?? null) ? $body['templates'] : [];
        foreach (array_keys(MailTemplateRepository::TEMPLATES) as $key) {
            $row = is_array($templates[$key] ?? null) ? $templates[$key] : [];
            $subject = (string) ($row['subject'] ?? '');
            $bodyText = (string) ($row['body'] ?? '');
            if ($subject !== '' || $bodyText !== '') {
                $this->mailTemplates->set($key, $subject, $bodyText);
            }
        }

        $templates = [];
        foreach (MailTemplateRepository::TEMPLATES as $key => $meta) {
            $templates[$key] = $meta + $this->mailTemplates->get($key);
        }

        return $this->json($ctx, [
            'message' => $this->translator->trans('mail_templates.saved'),
            'templates' => $templates,
        ]);
    }

    private function translations(RequestContext $ctx): ResponseInterface
    {
        return $this->json($ctx, [
            'catalogs' => $this->translations->listCatalogs(),
        ]);
    }

    private function saveTranslation(RequestContext $ctx): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $locale = (string) $ctx->input('locale', '');
        $contents = trim((string) $ctx->input('yaml', ''));
        $files = $ctx->request->getUploadedFiles();
        $file = $files['file'] ?? null;
        if ($file !== null && method_exists($file, 'getError') && $file->getError() === \UPLOAD_ERR_OK) {
            $contents = (string) $file->getStream()->getContents();
        }
        if ($contents === '') {
            throw AppError::create(
                'i18n.upload_missing',
                'Please upload a YAML file or paste catalogue contents',
                [],
                [
                    'Download an existing catalogue first and edit it',
                    'Or paste the full YAML into the text area',
                ],
                422,
            );
        }
        $this->translations->saveUpload($locale, $contents);
        $this->translator->reload();

        return $this->json($ctx, [
            'message' => $this->translator->trans('translations.uploaded', ['%locale%' => $locale]),
            'catalogs' => $this->translations->listCatalogs(),
        ]);
    }

    private function translationContents(RequestContext $ctx, string $locale): ResponseInterface
    {
        $contents = $this->translations->readContents($locale);
        if ($contents === null) {
            throw AppError::create('i18n.missing', 'Catalogue not found', [], [], 404);
        }

        return $this->json($ctx, [
            'locale' => $locale,
            'content' => $contents,
        ]);
    }

    private function deleteTranslation(RequestContext $ctx, string $locale): ResponseInterface
    {
        $this->requireCsrf($ctx);
        $this->translations->deleteOverride($locale);
        $this->translator->reload();

        return $this->json($ctx, [
            'message' => $this->translator->trans('translations.deleted', ['%locale%' => $locale]),
            'catalogs' => $this->translations->listCatalogs(),
        ]);
    }

    private function docsIndex(RequestContext $ctx): ResponseInterface
    {
        $pages = $this->docPages();
        $firstSlug = array_key_first($pages) ?? 'getting-started';

        return $this->docsShow($ctx, $firstSlug);
    }

    private function docsShow(RequestContext $ctx, string $slug): ResponseInterface
    {
        $pages = $this->docPages();
        if (!isset($pages[$slug])) {
            throw AppError::create('docs.missing', 'Documentation page not found', [], [], 404);
        }
        $locale = in_array($ctx->locale, ['de', 'en'], true) ? $ctx->locale : 'en';
        $file = dirname(__DIR__, 2) . '/resources/docs/' . $locale . '/' . $slug . '.md';
        if (!is_file($file)) {
            $file = dirname(__DIR__, 2) . '/resources/docs/en/' . $slug . '.md';
        }
        $markdown = is_file($file) ? (string) file_get_contents($file) : '# Missing';

        return $this->json($ctx, [
            'title' => $pages[$slug],
            'slug' => $slug,
            'pages' => $pages,
            'content_html' => $this->simpleMarkdown($markdown),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function docPages(): array
    {
        return [
            'getting-started' => $this->translator->trans('docs.getting_started'),
            'for-operators' => $this->translator->trans('docs.for_operators'),
            'for-users' => $this->translator->trans('docs.for_users'),
            'dns-setup' => $this->translator->trans('docs.dns_setup'),
            'update-clients' => $this->translator->trans('docs.update_clients'),
            'translations' => $this->translator->trans('docs.translations'),
            'configuration' => $this->translator->trans('docs.configuration'),
        ];
    }

    private function simpleMarkdown(string $md): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $md) ?: [];
        $html = '';
        $inCode = false;
        $inList = false;
        foreach ($lines as $line) {
            if (str_starts_with($line, '```')) {
                if ($inCode) {
                    $html .= '</code></pre>';
                    $inCode = false;
                } else {
                    if ($inList) {
                        $html .= '</ul>';
                        $inList = false;
                    }
                    $html .= '<pre class="code-block"><code>';
                    $inCode = true;
                }
                continue;
            }
            if ($inCode) {
                $html .= htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\n";
                continue;
            }
            if (preg_match('/^(#{1,3})\s+(.*)$/', $line, $m)) {
                if ($inList) {
                    $html .= '</ul>';
                    $inList = false;
                }
                $level = strlen($m[1]);
                $html .= '<h' . $level . '>' . htmlspecialchars($m[2], ENT_QUOTES, 'UTF-8') . '</h' . $level . '>';
                continue;
            }
            if (preg_match('/^[-*]\s+(.*)$/', $line, $m)) {
                if (!$inList) {
                    $html .= '<ul>';
                    $inList = true;
                }
                $html .= '<li>' . $this->inlineMd($m[1]) . '</li>';
                continue;
            }
            if (trim($line) === '') {
                if ($inList) {
                    $html .= '</ul>';
                    $inList = false;
                }
                continue;
            }
            if ($inList) {
                $html .= '</ul>';
                $inList = false;
            }
            $html .= '<p>' . $this->inlineMd($line) . '</p>';
        }
        if ($inCode) {
            $html .= '</code></pre>';
        }
        if ($inList) {
            $html .= '</ul>';
        }

        return $html;
    }

    private function inlineMd(string $text): string
    {
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $text = preg_replace('/`([^`]+)`/', '<code>$1</code>', $text) ?? $text;
        $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text) ?? $text;

        return $text;
    }

    /**
     * @param callable():ResponseInterface $next
     */
    private function requireAuth(RequestContext $ctx, callable $next): ResponseInterface
    {
        if (!$ctx->isAuthenticated()) {
            throw AppError::create('auth.required', 'Authentication required', [], [], 401);
        }

        return $next();
    }

    /**
     * @param callable():ResponseInterface $next
     */
    private function requireAdmin(RequestContext $ctx, callable $next): ResponseInterface
    {
        if (!$ctx->isAuthenticated()) {
            throw AppError::create('auth.required', 'Authentication required', [], [], 401);
        }
        if (!$ctx->isAdmin()) {
            throw AppError::create('auth.forbidden', 'Admin only', [], [], 403);
        }

        return $next();
    }

    /**
     * @return array<string, mixed>
     */
    private function requireDomainAccess(RequestContext $ctx, int $id): array
    {
        $domain = $this->domains->findById($id);
        if ($domain === null) {
            throw AppError::create('domain.missing', 'Domain not found', [], [], 404);
        }
        if (!$ctx->isAdmin() && (int) $domain['user_id'] !== (int) $ctx->user['id']) {
            throw AppError::create('domain.forbidden', 'Forbidden', [], [], 403);
        }

        return $domain;
    }

    private function requireCsrf(RequestContext $ctx): void
    {
        $token = (string) ($ctx->input('csrf', '') ?: $ctx->request->getHeaderLine('X-CSRF-Token'));
        $expected = (string) ($ctx->session['data']['csrf'] ?? $ctx->cookie('dyndns_csrf') ?? '');
        if ($expected === '' || !hash_equals($expected, $token)) {
            throw AppError::create('security.csrf', 'Invalid security token (CSRF)', [], [], 419);
        }
    }

    private function ensureCsrf(RequestContext $ctx): void
    {
        if ($ctx->sessionId === null || $ctx->session === null) {
            return;
        }
        if (empty($ctx->session['data']['csrf'])) {
            $ctx->session['data']['csrf'] = bin2hex(random_bytes(16));
            $this->auth->sessions()->save($ctx->sessionId, $ctx->session['data']);
        }
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function normalizeRole(string $role): string
    {
        $role = strtolower(trim($role));

        return in_array($role, ['admin', 'user'], true) ? $role : 'user';
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function publicUser(array $user): array
    {
        return [
            'id' => (int) ($user['id'] ?? 0),
            'email' => (string) ($user['email'] ?? ''),
            'display_name' => (string) ($user['display_name'] ?? ''),
            'role' => (string) ($user['role'] ?? 'user'),
            'locale' => (string) ($user['locale'] ?? 'en'),
            'is_active' => (int) ($user['is_active'] ?? 1) === 1,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(RequestContext $ctx, array $data, int $status = 200): ResponseInterface
    {
        if ($ctx->isAuthenticated()) {
            $this->ensureCsrf($ctx);
            $data['csrf'] = $ctx->session['data']['csrf'] ?? '';
        }

        return $this->html->json($data, $status);
    }

    private function jsonError(AppError $e, RequestContext $ctx): ResponseInterface
    {
        return $this->html->json([
            'error' => true,
            'code' => $e->errorCode,
            'message' => $e->getMessage(),
            'help' => $e->help,
            'csrf' => $ctx->session['data']['csrf'] ?? $ctx->cookie('dyndns_csrf') ?? '',
        ], $e->status);
    }
}
