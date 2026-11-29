<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Auth;

use Baconfist\Dyndns\Http\SessionStore;
use Baconfist\Dyndns\Mail\MailService;
use Baconfist\Dyndns\Security\RateLimiter;
use Baconfist\Dyndns\Settings\SettingsRepository;
use Baconfist\Dyndns\Support\AppError;
use Baconfist\Dyndns\User\UserRepository;
use Psr\Log\LoggerInterface;

/**
 * Login, logout, lockout, password reset, and session helpers.
 */
final class AuthService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly SessionStore $sessions,
        private readonly TotpService $totp,
        private readonly PendingLoginStore $pendingLogins,
        private readonly MailService $mail,
        private readonly SettingsRepository $settings,
        private readonly RateLimiter $rateLimiter,
        private readonly array $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{status:string,session_id?:string,user?:array<string,mixed>,pending_token?:string}
     * @throws AppError
     */
    public function attemptLogin(string $email, string $password, ?string $clientIp = null): array
    {
        $this->rateLimiter->hit(
            'login:' . strtolower($email) . ':' . ($clientIp ?? 'unknown'),
            20,
            60,
        );

        $user = $this->users->findByEmail($email);
        if ($user === null) {
            throw AppError::create(
                'auth.invalid_credentials',
                'Invalid e-mail or password',
                [],
                [
                    'Check that Caps Lock is off',
                    'Use the password-reset link if you forgot your password',
                ],
                401,
            );
        }

        $this->assertActiveUnlocked($user);

        if (!password_verify($password, $user['password_hash'])) {
            $this->registerFailedLogin($user);
            throw AppError::create(
                'auth.invalid_credentials',
                'Invalid e-mail or password',
                [],
                [
                    'Check that Caps Lock is off',
                    'Use the password-reset link if you forgot your password',
                ],
                401,
            );
        }

        if ((int) $user['totp_enabled'] === 1) {
            $token = $this->pendingLogins->create((int) $user['id']);

            return [
                'status' => 'totp_required',
                'pending_token' => $token,
                'email' => (string) $user['email'],
            ];
        }

        return $this->finalizeLogin($user);
    }

    /**
     * Complete a 2FA challenge (password already verified; only user_id is stored in DB).
     *
     * @return array{status:string,session_id?:string,user?:array<string,mixed>,pending_token?:string,totp_error?:bool}
     * @throws AppError
     */
    public function completeTotpLogin(string $pendingToken, string $totpCode, ?string $clientIp = null): array
    {
        $this->rateLimiter->hit(
            'totp:' . hash('sha256', $pendingToken) . ':' . ($clientIp ?? 'unknown'),
            10,
            60,
        );

        $userId = $this->pendingLogins->consume($pendingToken);
        if ($userId === null) {
            throw AppError::create(
                'auth.pending_expired',
                'Login challenge expired — please sign in again',
                [],
                ['The 2FA step is time-limited for security'],
                401,
            );
        }

        $user = $this->users->findById($userId);
        if ($user === null || !(int) $user['is_active']) {
            throw AppError::create('auth.inactive', 'This account is disabled', [], [], 403);
        }

        if (!$this->totp->verify((string) $user['totp_secret'], $totpCode)) {
            return [
                'status' => 'totp_required',
                'pending_token' => $this->pendingLogins->create($userId),
                'email' => (string) $user['email'],
                'totp_error' => true,
            ];
        }

        return $this->finalizeLogin($user);
    }

    /**
     * @param array<string, mixed> $user
     * @return array{status:string,session_id:string,user:array<string,mixed>}
     */
    private function finalizeLogin(array $user): array
    {
        $this->users->update((int) $user['id'], [
            'failed_logins' => 0,
            'locked_until' => null,
        ]);

        $sessionId = $this->sessions->create((int) $user['id'], [
            'role' => $user['role'],
            'email' => $user['email'],
        ]);

        $this->logger->info('User {email} logged in', ['email' => $user['email']]);

        return [
            'status' => 'ok',
            'session_id' => $sessionId,
            'user' => $user,
        ];
    }

    /**
     * @param array<string, mixed> $user
     * @throws AppError
     */
    private function assertActiveUnlocked(array $user): void
    {
        if (!(int) $user['is_active']) {
            throw AppError::create(
                'auth.inactive',
                'This account is disabled',
                [],
                ['Ask an administrator to re-enable your account'],
                403,
            );
        }

        if ($user['locked_until'] !== null && strtotime($user['locked_until'] . ' UTC') > time()) {
            throw AppError::create(
                'auth.locked',
                'Account temporarily locked until {until} UTC',
                ['until' => $user['locked_until']],
                [
                    'Wait until the lockout expires',
                    'Or ask an administrator to unlock the account',
                ],
                423,
            );
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    private function registerFailedLogin(array $user): void
    {
        $max = $this->settings->getInt(
            'security.max_login_attempts',
            (int) $this->config['security']['max_login_attempts'],
        );
        $lockout = $this->settings->getInt(
            'security.lockout_seconds',
            (int) $this->config['security']['lockout_seconds'],
        );
        $fails = (int) $user['failed_logins'] + 1;
        $lockedUntil = null;
        if ($fails >= $max) {
            $lockedUntil = gmdate('Y-m-d H:i:s', time() + $lockout);
            $fails = 0;
            $this->logger->warning('Locking user {email} until {until}', [
                'email' => $user['email'],
                'until' => $lockedUntil,
            ]);
        }
        $this->users->update((int) $user['id'], [
            'failed_logins' => $fails,
            'locked_until' => $lockedUntil,
        ]);
    }

    public function logout(string $sessionId): void
    {
        $this->sessions->destroy($sessionId);
    }

    /**
     * Rate-limit TOTP setup / disable attempts for an authenticated user.
     *
     * @throws AppError
     */
    public function rateLimitTotpSetup(int $userId, ?string $clientIp = null): void
    {
        $this->rateLimiter->hit(
            'totp_setup:' . $userId . ':' . ($clientIp ?? 'unknown'),
            10,
            60,
        );
    }

    /**
     * @throws AppError
     */
    public function requestPasswordReset(string $email, ?string $clientIp = null): void
    {
        $emailKey = strtolower(trim($email));
        $this->rateLimiter->hit('password_reset:ip:' . ($clientIp ?? 'unknown'), 5, 3600);
        $this->rateLimiter->hit('password_reset:email:' . $emailKey, 3, 3600);

        $user = $this->users->findByEmail($email);
        if ($user === null) {
            $this->logger->info('Password reset requested for unknown e-mail');
            return;
        }

        if (!$this->mail->isConfigured()) {
            throw AppError::create(
                'mail.not_configured',
                'Mail delivery is not configured yet',
                [],
                [
                    'Sign in as admin and open Settings → Mail',
                    'Set a valid SMTP DSN such as smtp://user:pass@smtp.example.com:587',
                    'Send a test e-mail before relying on password reset',
                ],
                503,
            );
        }

        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $ttl = (int) $this->config['app']['password_reset_ttl'];
        $expires = gmdate('Y-m-d H:i:s', time() + $ttl);

        $this->users->db()->query(
            'INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (:uid, :h, :e)',
            ['uid' => $user['id'], 'h' => $hash, 'e' => $expires],
        );

        $url = rtrim($this->config['app']['url'], '/') . '/reset-password?token=' . urlencode($token);
        $this->mail->sendTemplate($user['email'], 'password_reset', [
            'app_name' => (string) ($this->config['app']['name'] ?? 'Bacon DynDNS'),
            'email' => $user['email'],
            'reset_url' => $url,
            'ttl_seconds' => $ttl,
        ]);
        $this->logger->info('Password reset e-mail queued for {email}', ['email' => $user['email']]);
    }

    /**
     * @throws AppError
     */
    public function resetPassword(string $token, string $newPassword): void
    {
        if (strlen($newPassword) < 8) {
            throw AppError::create(
                'auth.password_short',
                'Password must be at least 8 characters',
                [],
                ['Choose a longer passphrase — length beats complexity'],
            );
        }

        $hash = hash('sha256', $token);
        $row = $this->users->db()->fetchOne(
            'SELECT * FROM password_resets WHERE token_hash = :h AND used_at IS NULL AND expires_at > datetime(\'now\')',
            ['h' => $hash],
        );
        if ($row === null) {
            throw AppError::create(
                'auth.reset_invalid',
                'Password reset link is invalid or expired',
                [],
                [
                    'Request a new reset link from the login page',
                    'Links expire after one hour by default',
                ],
                400,
            );
        }

        $this->users->setPassword((int) $row['user_id'], $newPassword);
        $this->users->db()->query(
            'UPDATE password_resets SET used_at = datetime(\'now\') WHERE id = :id',
            ['id' => $row['id']],
        );
        $this->sessions->destroyForUser((int) $row['user_id']);
        $this->logger->info('Password reset completed for user #{id}', ['id' => $row['user_id']]);
    }

    public function sessions(): SessionStore
    {
        return $this->sessions;
    }

    public function users(): UserRepository
    {
        return $this->users;
    }

    /**
     * True when any admin still uses the well-known default password "changeme".
     */
    public function adminStillUsingDefaultPassword(): bool
    {
        foreach ($this->users->all() as $user) {
            if ($user['role'] !== 'admin' || !(int) $user['is_active']) {
                continue;
            }
            if (password_verify('changeme', (string) $user['password_hash'])) {
                return true;
            }
        }

        return false;
    }
}
