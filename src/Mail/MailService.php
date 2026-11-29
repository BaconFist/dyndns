<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Mail;

use Baconfist\Dyndns\Settings\SettingsRepository;
use Baconfist\Dyndns\Support\AppError;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Outbound mail via Symfony Mailer DSN (SMTP, etc.).
 */
final class MailService
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly MailTemplateRepository $templates,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->settings->getBool('mail.enabled', false)
            && $this->settings->get('mail.dsn', '') !== ''
            && $this->settings->get('mail.from_address', '') !== '';
    }

    /**
     * @param array<string, string|int|float> $vars
     * @throws AppError
     */
    public function sendTemplate(string $to, string $templateKey, array $vars): void
    {
        $tpl = $this->templates->get($templateKey);
        $subject = $this->templates->render($tpl['subject'], $vars);
        $body = $this->templates->render($tpl['body'], $vars);
        $this->send($to, $subject, $body);
    }

    /**
     * @throws AppError
     */
    public function send(string $to, string $subject, string $textBody): void
    {
        if (!$this->isConfigured()) {
            throw AppError::create(
                'mail.not_configured',
                'Mail delivery is not configured yet',
                [],
                [
                    'Open Settings → Mail and enable mail',
                    'Provide a DSN, e.g. smtp://user:pass@host:587',
                    'Set a From address that your provider accepts',
                ],
                503,
            );
        }

        try {
            $transport = Transport::fromDsn((string) $this->settings->get('mail.dsn'));
            $mailer = new Mailer($transport);
            $email = (new Email())
                ->from(new Address(
                    (string) $this->settings->get('mail.from_address'),
                    (string) $this->settings->get('mail.from_name', 'Bacon DynDNS'),
                ))
                ->to($to)
                ->subject($subject)
                ->text($textBody);
            $mailer->send($email);
            $this->logger->info('Mail sent to {to}: {subject}', ['to' => $to, 'subject' => $subject]);
        } catch (Throwable $e) {
            $this->logger->error('Mail send failed: {message}', ['message' => $e->getMessage()]);
            throw AppError::create(
                'mail.send_failed',
                'Failed to send e-mail: {error}',
                ['error' => $e->getMessage()],
                [
                    'Verify the SMTP DSN (host, port, credentials)',
                    'Check that the container can reach the mail host',
                    'Inspect `docker compose logs` for the full error',
                ],
                502,
            );
        }
    }

    /**
     * @throws AppError
     */
    public function sendTest(string $to): void
    {
        $this->sendTemplate($to, 'test', [
            'app_name' => (string) $this->settings->get('app.name', 'Bacon DynDNS'),
            'email' => $to,
        ]);
    }
}
