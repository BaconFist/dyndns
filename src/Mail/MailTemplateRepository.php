<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Mail;

use Baconfist\Dyndns\Settings\SettingsRepository;

/**
 * Editable e-mail templates stored in settings (admin UI).
 *
 * Placeholders use {{name}} syntax, e.g. {{reset_url}}, {{app_name}}, {{email}}.
 */
final class MailTemplateRepository
{
    public const TEMPLATES = [
        'password_reset' => [
            'label' => 'Password reset',
            'placeholders' => ['app_name', 'email', 'reset_url', 'ttl_seconds'],
            'default_subject' => 'Password reset — {{app_name}}',
            'default_body' => "Hello,\n\nUse this link to reset your password (valid for {{ttl_seconds}} seconds):\n{{reset_url}}\n\nIf you did not request this, ignore this e-mail.\n\n— {{app_name}}\n",
        ],
        'test' => [
            'label' => 'Test e-mail',
            'placeholders' => ['app_name', 'email'],
            'default_subject' => '{{app_name}} test message',
            'default_body' => "This is a test message from {{app_name}}.\nIf you received it, mail settings are working.\n\nSent to: {{email}}\n",
        ],
    ];

    public function __construct(private readonly SettingsRepository $settings)
    {
    }

    /**
     * @return array{subject:string,body:string}
     */
    public function get(string $key): array
    {
        $meta = self::TEMPLATES[$key] ?? null;
        if ($meta === null) {
            return ['subject' => '', 'body' => ''];
        }

        return [
            'subject' => $this->settings->get("mail.template.{$key}.subject", $meta['default_subject']) ?? $meta['default_subject'],
            'body' => $this->settings->get("mail.template.{$key}.body", $meta['default_body']) ?? $meta['default_body'],
        ];
    }

    public function set(string $key, string $subject, string $body): void
    {
        if (!isset(self::TEMPLATES[$key])) {
            return;
        }
        $this->settings->set("mail.template.{$key}.subject", $subject);
        $this->settings->set("mail.template.{$key}.body", $body);
    }

    /**
     * @param array<string, string|int|float> $vars
     */
    public function render(string $template, array $vars): string
    {
        $out = $template;
        foreach ($vars as $name => $value) {
            $out = str_replace('{{' . $name . '}}', (string) $value, $out);
        }

        return $out;
    }

    /**
     * Seed defaults into settings if missing.
     */
    public function seedDefaults(): void
    {
        foreach (self::TEMPLATES as $key => $meta) {
            if ($this->settings->get("mail.template.{$key}.subject") === null) {
                $this->settings->set("mail.template.{$key}.subject", $meta['default_subject']);
            }
            if ($this->settings->get("mail.template.{$key}.body") === null) {
                $this->settings->set("mail.template.{$key}.body", $meta['default_body']);
            }
        }
    }
}
