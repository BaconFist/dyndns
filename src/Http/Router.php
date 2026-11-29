<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Http;

use Baconfist\Dyndns\Auth\AuthService;
use Baconfist\Dyndns\Auth\TotpService;
use Baconfist\Dyndns\Dns\DnsPropagationChecker;
use Baconfist\Dyndns\Domain\AllowedPatternRepository;
use Baconfist\Dyndns\Domain\DnsRecordRepository;
use Baconfist\Dyndns\Domain\DomainRepository;
use Baconfist\Dyndns\Domain\HostRepository;
use Baconfist\Dyndns\I18n\LiveTranslator;
use Baconfist\Dyndns\I18n\TranslationCatalog;
use Baconfist\Dyndns\Mail\MailService;
use Baconfist\Dyndns\Mail\MailTemplateRepository;
use Baconfist\Dyndns\Settings\SettingsRepository;
use Baconfist\Dyndns\Statistics\StatisticsService;
use Baconfist\Dyndns\Update\UpdateService;
use Baconfist\Dyndns\User\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\Http\Message\Response;
use Throwable;

/**
 * Front controller: Vue SPA, JSON API, DynDNS update endpoint.
 */
final class Router
{
    private HtmlRenderer $html;

    private ApiRouter $api;

    public function __construct(
        private readonly string $basePath,
        private readonly array $config,
        private readonly LoggerInterface $logger,
        private readonly AuthService $auth,
        private readonly UserRepository $users,
        private readonly DomainRepository $domains,
        private readonly HostRepository $hosts,
        private readonly DnsRecordRepository $dnsRecords,
        private readonly AllowedPatternRepository $allowedPatterns,
        private readonly UpdateService $update,
        private readonly SettingsRepository $settings,
        private readonly StatisticsService $stats,
        private readonly TotpService $totp,
        private readonly MailService $mail,
        private readonly MailTemplateRepository $mailTemplates,
        private readonly TranslationCatalog $translations,
        private readonly DnsPropagationChecker $dnsCheck,
        private readonly LiveTranslator $translator,
    ) {
        $this->html = new HtmlRenderer(
            (bool) ($config['app']['secure_cookies'] ?? false),
            (int) ($config['app']['session_lifetime'] ?? 86400),
        );
        $this->api = new ApiRouter(
            $config,
            $auth,
            $users,
            $domains,
            $hosts,
            $dnsRecords,
            $allowedPatterns,
            $settings,
            $stats,
            $dnsCheck,
            $totp,
            $mail,
            $mailTemplates,
            $translations,
            $translator,
            $this->html,
        );
    }

    public function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $ctx = new RequestContext($request);
        $this->bootContext($ctx);

        $path = $ctx->path();

        try {
            if (str_starts_with($path, '/assets/') || str_starts_with($path, '/ui/assets/')) {
                return $this->asset($path);
            }
            if ($path === '/ui' || str_starts_with($path, '/ui/')) {
                return $this->spa($path);
            }
            if ($path === '/nic/update' || $path === '/update') {
                return $this->handleUpdate($ctx);
            }
            if (str_starts_with($path, '/api/')) {
                return $this->api->dispatch($ctx);
            }
            if ($path === '/') {
                return $this->html->redirect('/ui/');
            }
            if ($path === '/logout') {
                return $this->logout($ctx);
            }

            return $this->legacyRedirect($path, $ctx->request->getUri()->getQuery());
        } catch (Throwable $e) {
            $this->logger->error('Router error: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return $this->html->text("Internal Server Error\n", 500);
        }
    }

    private function bootContext(RequestContext $ctx): void
    {
        $ctx->trustForwarded = $this->settings->getBool('security.trust_forwarded', false);
        $rawProxies = (string) $this->settings->get('security.trusted_proxies', '');
        $ctx->trustedProxies = array_values(array_filter(array_map(
            'trim',
            preg_split('/[\s,;]+/', $rawProxies) ?: [],
        )));

        $sessionId = $ctx->cookie('dyndns_session');
        if ($sessionId) {
            $session = $this->auth->sessions()->load($sessionId);
            if ($session !== null) {
                $ctx->sessionId = $sessionId;
                $ctx->session = $session;
                $ctx->user = $this->users->findById($session['user_id']);
                if ($ctx->user === null || !(int) $ctx->user['is_active']) {
                    $this->auth->sessions()->destroy($sessionId);
                    $ctx->sessionId = null;
                    $ctx->session = null;
                    $ctx->user = null;
                } elseif (empty($session['data']['csrf'])) {
                    $session['data']['csrf'] = bin2hex(random_bytes(16));
                    $this->auth->sessions()->save($sessionId, $session['data']);
                    $ctx->session = $session;
                }
            }
        }

        $locale = $ctx->user['locale']
            ?? $ctx->cookie('dyndns_locale')
            ?? $this->settings->get('app.default_locale', $this->config['app']['default_locale']);
        if (!$this->translator->isAvailable((string) $locale)) {
            $locale = $this->config['app']['default_locale'];
        }
        $ctx->locale = (string) $locale;
        $this->translator->setLocale($ctx->locale);
    }

    private function handleUpdate(RequestContext $ctx): ResponseInterface
    {
        $auth = $ctx->request->getHeaderLine('Authorization');
        $basicUser = null;
        $basicPass = null;
        $headerToken = trim($ctx->request->getHeaderLine('X-Update-Token'));
        if (str_starts_with($auth, 'Basic ')) {
            $decoded = base64_decode(substr($auth, 6), true) ?: '';
            if (str_contains($decoded, ':')) {
                [$basicUser, $basicPass] = explode(':', $decoded, 2);
            }
        } elseif (str_starts_with($auth, 'Bearer ')) {
            $headerToken = trim(substr($auth, 7)) ?: $headerToken;
        }

        $result = $this->update->handle(
            $ctx->query() + $ctx->body(),
            $basicUser,
            $basicPass,
            $ctx->clientIp(),
            $headerToken !== '' ? $headerToken : null,
        );

        return $this->html->text($result['body'], $result['http']);
    }

    private function spa(string $path): ResponseInterface
    {
        if (str_starts_with($path, '/ui/assets/')) {
            return $this->asset($path);
        }
        $index = $this->basePath . '/public/ui/index.html';
        if (!is_file($index)) {
            return $this->html->text(
                "Vue UI is not built yet. Rebuild the Docker image (frontend stage).\n",
                503,
            );
        }

        return new Response(200, ['Content-Type' => 'text/html; charset=utf-8'], (string) file_get_contents($index));
    }

    private function asset(string $path): ResponseInterface
    {
        if (str_starts_with($path, '/ui/assets/')) {
            $relative = substr($path, strlen('/ui/assets/'));
            $baseDir = $this->basePath . '/public/ui/assets/';
        } else {
            $relative = substr($path, strlen('/assets/'));
            $baseDir = $this->basePath . '/public/assets/';
        }
        $relative = str_replace(['..', "\0"], '', $relative);
        $file = $baseDir . $relative;
        if (!is_file($file)) {
            return $this->html->text("Not found\n", 404);
        }
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $types = [
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'mjs' => 'application/javascript; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'woff2' => 'font/woff2',
            'map' => 'application/json',
        ];

        return new Response(200, [
            'Content-Type' => $types[$ext] ?? 'application/octet-stream',
            'Cache-Control' => 'public, max-age=86400',
        ], file_get_contents($file) ?: '');
    }

    private function logout(RequestContext $ctx): ResponseInterface
    {
        if ($ctx->sessionId) {
            $this->auth->logout($ctx->sessionId);
        }

        return $this->html->redirectWithClearCookie('/ui/login');
    }

    private function legacyRedirect(string $path, string $query): ResponseInterface
    {
        $suffix = $query !== '' ? '?' . $query : '';
        $target = match (true) {
            $path === '/login' => '/ui/login',
            $path === '/forgot-password' => '/ui/forgot-password',
            $path === '/reset-password' => '/ui/reset-password',
            str_starts_with($path, '/hosts') => '/ui/domains',
            str_starts_with($path, '/settings/') => '/ui/settings',
            (bool) preg_match('#^/(domains|profile|users|settings|docs)(/.*)?$#', $path) => '/ui' . $path,
            default => null,
        };
        if ($target === null) {
            return $this->html->text("Not found\n", 404);
        }

        return $this->html->redirect($target . $suffix);
    }
}
