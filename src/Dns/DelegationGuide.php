<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Dns;

use Baconfist\Dyndns\Support\Hostname;
use Baconfist\Dyndns\Support\Ip;

/**
 * Builds registrar NS instructions for an authoritative zone.
 *
 * Prefer an out-of-zone nameserver (e.g. ns1.example.com). If the NS name sits
 * inside the parent zone, a normal A/AAAA for that same host is mandatory.
 */
final class DelegationGuide
{
    /**
     * @return array<string, mixed>
     */
    public function forZone(
        string $zone,
        string $nameserverHostname,
        int $ttl,
        string $publicIpv4 = '',
        string $publicIpv6 = '',
    ): array {
        $zone = Hostname::normalize($zone);
        $ns = $this->sanitizeNameserver($nameserverHostname);
        $parent = Hostname::parentZone($zone);
        $isApex = $parent === '' || !str_contains($parent, '.');
        $panelZone = $isApex ? $zone : ($parent !== '' ? $parent : $zone);

        $nsHost = $isApex ? '@' : (
            $parent !== '' && str_ends_with($zone, '.' . $parent)
                ? substr($zone, 0, -(strlen($parent) + 1))
                : '@'
        );

        if ($ns === '' || $zone === '') {
            return [
                'zone' => $zone,
                'parent' => $parent,
                'is_apex' => $isApex,
                'nameserver' => '',
                'parent_label' => $panelZone,
                'ns_host' => $nsHost,
                'glue_needed' => false,
                'glue_host' => null,
                'glue_hint' => '',
                'instruction' => '',
                'records' => [],
            ];
        }

        $glueHost = null;
        if ($panelZone !== '' && ($ns === $panelZone || str_ends_with($ns, '.' . $panelZone))) {
            $glueHost = $ns === $panelZone
                ? '@'
                : substr($ns, 0, -(strlen($panelZone) + 1));
        }

        // Required at the registrar: NS only.
        $records = [[
            'id' => 'ns',
            'step' => 1,
            'type' => 'NS',
            'host' => $nsHost,
            'value' => $ns . '.',
            'ttl' => (string) max(300, $ttl),
            'check_name' => $zone,
            'expected' => $ns,
            'checkable' => true,
            'note' => 'delegation',
        ]];

        $glueHint = '';
        $v4 = $this->sanitizePublicV4($publicIpv4);
        $v6 = $this->sanitizePublicV6($publicIpv6);
        if ($glueHost !== null) {
            $parts = [];
            if ($v4 !== '') {
                $parts[] = 'A ' . $glueHost . ' → ' . $v4;
            }
            if ($v6 !== '') {
                $parts[] = 'AAAA ' . $glueHost . ' → ' . $v6;
            }
            $glueHint = $parts !== []
                ? sprintf(
                    'In %s also create a normal A/AAAA record for the same host as the nameserver: %s. (DNS panels rarely call this “glue” — it is just an A record. Without it, the internet cannot find the IP of %s.)',
                    $panelZone,
                    implode('; ', $parts),
                    $ns,
                )
                : sprintf(
                    'In %s also create a normal A (and optional AAAA) record for host matching %s, pointing to this server’s public IP. Without that A record, the internet cannot find the nameserver IP.',
                    $panelZone,
                    $ns,
                );

            if ($v4 !== '') {
                $records[] = [
                    'id' => 'glue-a',
                    'step' => 2,
                    'type' => 'A',
                    'host' => $glueHost,
                    'value' => $v4,
                    'ttl' => (string) max(300, $ttl),
                    'check_name' => $ns,
                    'expected' => $v4,
                    'checkable' => true,
                    'note' => 'glue',
                ];
            }
            if ($v6 !== '') {
                $records[] = [
                    'id' => 'glue-aaaa',
                    'step' => 2,
                    'type' => 'AAAA',
                    'host' => $glueHost,
                    'value' => $v6,
                    'ttl' => (string) max(300, $ttl),
                    'check_name' => $ns,
                    'expected' => $v6,
                    'checkable' => true,
                    'note' => 'glue',
                ];
            }
        }

        $instruction = sprintf(
            'In the DNS settings of %s, create: %s NS %s%s',
            $panelZone,
            $nsHost,
            $ns . '.',
            $glueHost !== null
                ? sprintf(
                    '. Also create a normal A record: host “%s” → this server’s IPv4 (required — otherwise nobody can resolve the nameserver)',
                    $glueHost,
                )
                : '',
        );

        return [
            'zone' => $zone,
            'parent' => $parent,
            'is_apex' => $isApex,
            'nameserver' => $ns,
            'parent_label' => $panelZone,
            'ns_host' => $nsHost,
            'glue_needed' => $glueHost !== null,
            'glue_host' => $glueHost,
            'glue_hint' => $glueHint,
            'instruction' => $instruction,
            'records' => $records,
        ];
    }

    /**
     * @param array<string, mixed> $pattern
     * @return array<string, mixed>
     */
    public function forAllowedPattern(
        array $pattern,
        string $nameserverHostname,
        int $ttl,
        string $publicIpv4 = '',
        string $publicIpv6 = '',
    ): array {
        $zone = Hostname::zoneFromPattern((string) $pattern['pattern']);
        $guide = $this->forZone($zone, $nameserverHostname, $ttl, $publicIpv4, $publicIpv6);
        $guide['pattern'] = (string) $pattern['pattern'];
        $guide['pattern_id'] = (int) ($pattern['id'] ?? 0);

        return $guide;
    }

    private function sanitizeNameserver(string $ns): string
    {
        $ns = Hostname::normalize($ns);
        if ($ns === '' || Ip::isExampleHostname($ns)) {
            return '';
        }

        return $ns;
    }

    private function sanitizePublicV4(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '' || !Ip::isValidV4($ip) || Ip::isDocumentationV4($ip)) {
            return '';
        }

        return $ip;
    }

    private function sanitizePublicV6(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '' || !Ip::isValidV6($ip) || Ip::isDocumentationV6($ip)) {
            return '';
        }

        return $ip;
    }
}
