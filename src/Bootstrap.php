<?php

declare(strict_types=1);

namespace Baconfist\Dyndns;

use Dotenv\Dotenv;
use Baconfist\Dyndns\Auth\AuthService;
use Baconfist\Dyndns\Auth\PendingLoginStore;
use Baconfist\Dyndns\Auth\TotpService;
use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Database\Migrator;
use Baconfist\Dyndns\Dns\DnsPropagationChecker;
use Baconfist\Dyndns\Dns\DnsServer;
use Baconfist\Dyndns\Domain\AllowedPatternRepository;
use Baconfist\Dyndns\Domain\DnsRecordRepository;
use Baconfist\Dyndns\Domain\DomainRepository;
use Baconfist\Dyndns\Domain\HostRepository;
use Baconfist\Dyndns\Http\Router;
use Baconfist\Dyndns\Http\SessionStore;
use Baconfist\Dyndns\I18n\LiveTranslator;
use Baconfist\Dyndns\I18n\TranslationCatalog;
use Baconfist\Dyndns\Mail\MailService;
use Baconfist\Dyndns\Mail\MailTemplateRepository;
use Baconfist\Dyndns\Security\RateLimiter;
use Baconfist\Dyndns\Security\Secret;
use Baconfist\Dyndns\Settings\SettingsRepository;
use Baconfist\Dyndns\Statistics\StatisticsService;
use Baconfist\Dyndns\Update\UpdateService;
use Baconfist\Dyndns\User\UserRepository;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\PsrLogMessageProcessor;
use Psr\Log\LoggerInterface;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Middleware\RequestBodyBufferMiddleware;
use React\Http\Middleware\RequestBodyParserMiddleware;
use React\Socket\SocketServer;

/**
 * Wires dependencies and starts the ReactPHP loop.
 */
final class Bootstrap
{
    public function __construct(
        private readonly string $basePath,
        private readonly array $config,
        private readonly LoggerInterface $logger,
        private readonly Database $database,
        private readonly Application $application,
    ) {
    }

    public static function create(string $basePath): self
    {
        if (is_file($basePath . '/.env')) {
            Dotenv::createImmutable($basePath)->safeLoad();
        }

        $config = require $basePath . '/config/defaults.php';
        date_default_timezone_set($config['app']['timezone']);

        $logger = self::createLogger($config);
        $logger->info('Starting DynDNS Server', [
            'env' => $config['app']['env'],
            'http' => $config['http']['host'] . ':' . $config['http']['port'],
            'dns' => $config['dns']['host'] . ':' . $config['dns']['port'],
        ]);

        $dbPath = $config['database']['path'];
        $dbDir = dirname($dbPath);
        if (!is_dir($dbDir)) {
            mkdir($dbDir, 0775, true);
        }

        $database = new Database('sqlite:' . $dbPath);
        (new Migrator($database, $logger))->migrate();

        $settings = new SettingsRepository($database);
        $settings->seedDefaults([
            'mail.enabled' => $config['mail']['enabled'] ? '1' : '0',
            'mail.dsn' => $config['mail']['dsn'],
            'mail.from_address' => $config['mail']['from_address'],
            'mail.from_name' => $config['mail']['from_name'],
            'dns.ttl' => (string) $config['dns']['ttl'],
            'dns.nameserver_hostname' => $config['dns']['nameserver_hostname'],
            'dns.public_ip' => '',
            'dns.public_ipv6' => '',
            'dns.check_resolvers' => DnsPropagationChecker::defaultResolversText(),
            'security.trust_forwarded' => '0',
            'security.trusted_proxies' => '',
            'app.default_locale' => $config['app']['default_locale'],
            'security.max_login_attempts' => (string) $config['security']['max_login_attempts'],
            'security.lockout_seconds' => (string) $config['security']['lockout_seconds'],
            'app.name' => $config['app']['name'],
        ]);

        $config['mail']['enabled'] = $settings->getBool('mail.enabled', false);
        $config['mail']['dsn'] = $settings->get('mail.dsn', $config['mail']['dsn']);
        $config['mail']['from_address'] = $settings->get('mail.from_address', $config['mail']['from_address']);
        $config['mail']['from_name'] = $settings->get('mail.from_name', $config['mail']['from_name']);
        $config['dns']['ttl'] = $settings->getInt('dns.ttl', $config['dns']['ttl']);
        $config['dns']['nameserver_hostname'] = $settings->get('dns.nameserver_hostname', '');
        $config['app']['default_locale'] = $settings->get('app.default_locale', $config['app']['default_locale']);
        $config['app']['name'] = $settings->get('app.name', $config['app']['name']);

        $secureEnv = getenv('SECURE_COOKIES');
        if ($secureEnv === '1' || strcasecmp((string) $secureEnv, 'true') === 0) {
            $config['app']['secure_cookies'] = true;
        } elseif ($secureEnv === '0' || strcasecmp((string) $secureEnv, 'false') === 0) {
            $config['app']['secure_cookies'] = false;
        } else {
            $config['app']['secure_cookies'] = str_starts_with((string) $config['app']['url'], 'https://');
        }

        $secret = new Secret((string) $config['app']['secret']);
        $isProduction = ($config['app']['env'] ?? 'production') === 'production';
        if ($secret->isInsecureDefault()) {
            if ($isProduction) {
                throw new \RuntimeException(
                    'APP_SECRET is insecure. Set a long random value in .env '
                    . '(e.g. openssl rand -hex 32) before running in production.',
                );
            }
            $logger->warning('APP_SECRET is insecure — set a long random value in .env');
        }

        $catalog = new TranslationCatalog($basePath, $database);
        $translator = new LiveTranslator(
            $basePath,
            (string) $config['app']['default_locale'],
            $config['app']['available_locales'],
            $catalog,
        );
        $config['app']['available_locales'] = $translator->availableLocales();

        $mailTemplates = new MailTemplateRepository($settings);
        $mailTemplates->seedDefaults();

        $users = new UserRepository($database);
        $userCount = (int) ($database->fetchOne('SELECT COUNT(*) AS c FROM users')['c'] ?? 0);
        $defaultAdminHash = '$2a$12$tC3Zu17FU6eLgfjBCBZa2uAzraigj4nwbx3xZc24tby8X8R.l4cy6';
        if (
            $userCount === 0
            && $isProduction
            && (string) $config['admin']['password'] === $defaultAdminHash
            && getenv('ALLOW_DEFAULT_ADMIN') !== '1'
        ) {
            throw new \RuntimeException(
                'Refusing to create bootstrap admin with the default “changeme” password hash. '
                . 'Set ADMIN_PASSWORD to a unique bcrypt hash, or ALLOW_DEFAULT_ADMIN=1 for labs only.',
            );
        }
        $users->ensureBootstrapAdmin(
            $config['admin']['email'],
            $config['admin']['password'],
            $logger,
            (string) $config['app']['default_locale'],
        );

        // Explicit ADMIN_PASSWORD in the environment resets that admin on every start.
        $adminPasswordEnv = getenv('ADMIN_PASSWORD');
        $sessionsEarly = new SessionStore($database, $config['app']['session_lifetime']);
        if ($adminPasswordEnv !== false && $adminPasswordEnv !== '') {
            $updatedAdminId = $users->syncAdminPasswordFromEnv(
                (string) $config['admin']['email'],
                $adminPasswordEnv,
                $logger,
            );
            if ($updatedAdminId !== null) {
                $sessionsEarly->destroyForUser($updatedAdminId);
            }
        }

        $allowedPatterns = new AllowedPatternRepository($database);
        $domains = new DomainRepository($database, $allowedPatterns);
        $hosts = new HostRepository($database);
        $dnsRecords = new DnsRecordRepository($database);
        $sessions = $sessionsEarly;
        $pendingLogins = new PendingLoginStore($database, $secret);
        $rateLimiter = new RateLimiter($database);
        $totp = new TotpService($config['app']['name']);
        $mail = new MailService($settings, $mailTemplates, $logger);
        $auth = new AuthService(
            $users,
            $sessions,
            $totp,
            $pendingLogins,
            $mail,
            $settings,
            $rateLimiter,
            $config,
            $logger,
        );
        $update = new UpdateService(
            $hosts,
            $domains,
            $users,
            $database,
            $logger,
            $rateLimiter,
            (int) ($config['security']['update_rate_limit'] ?? 60),
        );
        $stats = new StatisticsService($database, (string) ($config['logging']['file'] ?? ''));
        $dnsCheck = new DnsPropagationChecker($settings);

        if ($auth->adminStillUsingDefaultPassword()) {
            $logger->critical('An admin account still uses the default password “changeme” — change it immediately');
        }

        $router = new Router(
            $basePath,
            $config,
            $logger,
            $auth,
            $users,
            $domains,
            $hosts,
            $dnsRecords,
            $allowedPatterns,
            $update,
            $settings,
            $stats,
            $totp,
            $mail,
            $mailTemplates,
            $catalog,
            $dnsCheck,
            $translator,
        );

        $application = new Application($config, $logger, $router);

        return new self($basePath, $config, $logger, $database, $application);
    }

    public function run(): void
    {
        $loop = Loop::get();

        $httpHost = $this->config['http']['host'];
        $httpPort = $this->config['http']['port'];
        $httpSocket = new SocketServer(sprintf('%s:%d', $httpHost, $httpPort), [], $loop);

        $http = new HttpServer(
            $loop,
            new RequestBodyBufferMiddleware(2 * 1024 * 1024),
            new RequestBodyParserMiddleware(),
            $this->application->httpHandler(),
        );
        $http->listen($httpSocket);
        $this->logger->info(sprintf('HTTP listening on %s:%d', $httpHost, $httpPort));

        $dns = new DnsServer(
            $this->database,
            $this->logger,
            (int) $this->config['dns']['ttl'],
        );
        $dns->listen(
            $this->config['dns']['host'],
            (int) $this->config['dns']['port'],
            $loop,
        );

        $this->logger->info('DynDNS Server ready');
        $loop->run();
    }

    private static function createLogger(array $config): LoggerInterface
    {
        $level = Level::fromName(strtoupper((string) $config['logging']['level']));
        $formatter = new LineFormatter(
            "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
            'Y-m-d H:i:s',
            true,
            true,
        );
        $stdout = new StreamHandler('php://stdout', $level);
        $stdout->setFormatter($formatter);

        $logFile = (string) ($config['logging']['file'] ?? '');
        $logger = new Logger('dyndns');
        $logger->pushHandler($stdout);
        if ($logFile !== '') {
            $dir = dirname($logFile);
            if (!is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $file = new RotatingFileHandler($logFile, 7, $level, true, 0664);
            $file->setFormatter($formatter);
            $logger->pushHandler($file);
        }
        $logger->pushProcessor(new PsrLogMessageProcessor());

        return $logger;
    }
}
