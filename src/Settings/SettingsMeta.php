<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Settings;

use Baconfist\Dyndns\I18n\LiveTranslator;

/**
 * Labels/help/types for settings shown in the Vue admin UI.
 */
final class SettingsMeta
{
    public function __construct(private readonly LiveTranslator $translator)
    {
    }

    /**
     * @return array<string, array{label:string,help:string,type:string,group:string}>
     */
    public function all(): array
    {
        $t = fn (string $id): string => $this->translator->trans($id);

        return [
            'app.name' => [
                'label' => $t('settings_fields.app_name'),
                'help' => $t('settings_fields.app_name_help'),
                'type' => 'text',
                'group' => 'app',
            ],
            'app.default_locale' => [
                'label' => $t('settings_fields.default_locale'),
                'help' => $t('settings_fields.default_locale_help'),
                'type' => 'select',
                'group' => 'app',
            ],
            'dns.ttl' => [
                'label' => $t('settings_fields.dns_ttl'),
                'help' => $t('settings_fields.dns_ttl_help'),
                'type' => 'number',
                'group' => 'dns',
            ],
            // nameserver + public IPs are edited on Domains (next to NS guides), not here
            'dns.check_resolvers' => [
                'label' => $t('settings_fields.check_resolvers'),
                'help' => $t('settings_fields.check_resolvers_help'),
                'type' => 'textarea',
                'group' => 'dns',
            ],
            'mail.enabled' => [
                'label' => $t('settings_fields.mail_enabled'),
                'help' => $t('settings_fields.mail_enabled_help'),
                'type' => 'checkbox',
                'group' => 'mail',
            ],
            'mail.dsn' => [
                'label' => $t('settings_fields.mail_dsn'),
                'help' => $t('settings_fields.mail_dsn_help'),
                'type' => 'text',
                'group' => 'mail',
            ],
            'mail.from_address' => [
                'label' => $t('settings_fields.mail_from'),
                'help' => $t('settings_fields.mail_from_help'),
                'type' => 'text',
                'group' => 'mail',
            ],
            'mail.from_name' => [
                'label' => $t('settings_fields.mail_from_name'),
                'help' => $t('settings_fields.mail_from_name_help'),
                'type' => 'text',
                'group' => 'mail',
            ],
            'security.max_login_attempts' => [
                'label' => $t('settings_fields.max_login'),
                'help' => $t('settings_fields.max_login_help'),
                'type' => 'number',
                'group' => 'security',
            ],
            'security.lockout_seconds' => [
                'label' => $t('settings_fields.lockout'),
                'help' => $t('settings_fields.lockout_help'),
                'type' => 'number',
                'group' => 'security',
            ],
            'security.trust_forwarded' => [
                'label' => $t('settings_fields.trust_forwarded'),
                'help' => $t('settings_fields.trust_forwarded_help'),
                'type' => 'checkbox',
                'group' => 'security',
            ],
            'security.trusted_proxies' => [
                'label' => $t('settings_fields.trusted_proxies'),
                'help' => $t('settings_fields.trusted_proxies_help'),
                'type' => 'textarea',
                'group' => 'security',
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->all());
    }

    /**
     * @return array<string, string>
     */
    public function groups(): array
    {
        $t = fn (string $id): string => $this->translator->trans($id);

        return [
            'app' => $t('settings.group_app'),
            'dns' => $t('settings.group_dns'),
            'mail' => $t('settings.group_mail'),
            'security' => $t('settings.group_security'),
        ];
    }
}
