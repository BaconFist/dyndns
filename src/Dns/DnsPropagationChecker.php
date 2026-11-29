<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Dns;

use Baconfist\Dyndns\Settings\SettingsRepository;
use Baconfist\Dyndns\Support\Ip;

/**
 * Queries configured public resolvers to verify host answers and domain delegation.
 */
final class DnsPropagationChecker
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly DnsClient $client = new DnsClient(),
    ) {
    }

    /**
     * Default resolvers shown/seeded in settings (one per line).
     */
    public static function defaultResolversText(): string
    {
        return "8.8.8.8\n1.1.1.1\n9.9.9.9";
    }

    /**
     * @return list<string>
     */
    public function resolvers(): array
    {
        $raw = (string) $this->settings->get('dns.check_resolvers', self::defaultResolversText());
        $list = preg_split('/[\s,;]+/', trim($raw)) ?: [];
        $out = [];
        foreach ($list as $item) {
            $item = trim($item);
            if ($item === '' || filter_var($item, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            // Block private / loopback / link-local / metadata (SSRF via admin settings).
            if (Ip::isDisallowedResolver($item)) {
                continue;
            }
            $out[] = $item;
        }

        return array_values(array_unique($out));
    }

    /**
     * Check NS + glue records for a domain against public resolvers.
     *
     * @param array{
     *   zone:string,
     *   nameserver:string,
     *   records:list<array{id:string,type:string,host:string,value:string,check_name:string,expected:string}>
     * } $guide
     * @return array{
     *   ran:bool,
     *   resolvers:list<string>,
     *   records:list<array{
     *     id:string,
     *     type:string,
     *     host:string,
     *     value:string,
     *     status:string,
     *     ok:bool,
     *     seen:list<string>,
     *     details:list<array{resolver:string,status:string,seen:list<string>,error:?string}>
     *   }>,
     *   all_ok:bool
     * }
     */
    public function checkDomain(array $guide): array
    {
        $resolvers = $this->resolvers();
        if ($guide['nameserver'] === '' || $resolvers === []) {
            return [
                'ran' => false,
                'resolvers' => $resolvers,
                'records' => [],
                'all_ok' => false,
            ];
        }

        $checked = [];
        $allOk = true;
        foreach ($guide['records'] as $record) {
            if (($record['id'] ?? '') === 'dynamic') {
                continue;
            }
            $details = [];
            $aggregateSeen = [];
            $statuses = [];
            foreach ($resolvers as $resolver) {
                $seen = [];
                $error = null;
                try {
                    $type = match (strtoupper((string) $record['type'])) {
                        'NS' => DnsPacket::TYPE_NS,
                        'AAAA' => DnsPacket::TYPE_AAAA,
                        default => DnsPacket::TYPE_A,
                    };
                    $seen = $this->client->query($resolver, $record['check_name'], $type);
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
                $status = $this->matchStatus((string) $record['expected'], $seen, $error);
                $statuses[] = $status;
                foreach ($seen as $s) {
                    $aggregateSeen[] = $s;
                }
                $details[] = [
                    'resolver' => $resolver,
                    'status' => $status,
                    'seen' => $seen,
                    'error' => $error,
                ];
            }

            $overall = $this->aggregateStatus($statuses);
            $ok = $overall === 'match';
            if (!$ok) {
                $allOk = false;
            }

            $checked[] = [
                'id' => $record['id'],
                'type' => $record['type'],
                'host' => $record['host'],
                'value' => $record['value'],
                'status' => $overall,
                'ok' => $ok,
                'seen' => array_values(array_unique($aggregateSeen)),
                'details' => $details,
            ];
        }

        return [
            'ran' => true,
            'resolvers' => $resolvers,
            'records' => $checked,
            'all_ok' => $allOk,
        ];
    }

    /**
     * Compare configured DynDNS A/AAAA + zone records against public resolvers.
     *
     * @param array<string, mixed> $domain domain row
     * @param list<array<string, mixed>> $zoneRecords
     * @return array{
     *   hostname:string,
     *   resolvers:list<string>,
     *   rows:list<array{
     *     resolver:string,
     *     group:string,
     *     type:string,
     *     name:string,
     *     expected:string,
     *     expected_label:string,
     *     seen:list<string>,
     *     seen_label:string,
     *     status:string,
     *     ok:bool,
     *     error:?string
     *   }>,
     *   all_ok:bool,
     *   ran:bool
     * }
     */
    public function checkDomainRecords(array $domain, array $zoneRecords): array
    {
        $hostname = (string) $domain['pattern'];
        $resolvers = $this->resolvers();
        $checks = $this->buildExpectedChecks($hostname, $domain, $zoneRecords);

        if ($resolvers === [] || $checks === []) {
            return [
                'hostname' => $hostname,
                'resolvers' => $resolvers,
                'rows' => [],
                'all_ok' => false,
                'ran' => false,
            ];
        }

        $rows = [];
        $allOk = true;
        // Group output by resolver so the UI table reads one resolver at a time.
        foreach ($resolvers as $resolver) {
            foreach ($checks as $check) {
                $seen = [];
                $error = null;
                try {
                    $seen = $this->client->query($resolver, $check['name'], $check['type_code']);
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
                $status = $this->matchStatus($check['expected'], $seen, $error, $check['type']);
                $ok = $status === 'match';
                if (!$ok) {
                    $allOk = false;
                }
                $rows[] = [
                    'resolver' => $resolver,
                    'group' => $check['group'],
                    'type' => $check['type'],
                    'name' => $check['name'],
                    'expected' => $check['expected'],
                    'expected_label' => $check['expected_label'],
                    'seen' => $seen,
                    'seen_label' => $seen === [] ? '—' : implode(', ', $seen),
                    'status' => $status === 'match' ? 'ok' : 'failed',
                    'ok' => $ok,
                    'error' => $error,
                ];
            }
        }

        return [
            'hostname' => $hostname,
            'resolvers' => $resolvers,
            'rows' => $rows,
            'all_ok' => $allOk,
            'ran' => true,
        ];
    }

    /**
     * @param array<string, mixed> $host row from hosts table
     * @return array{
     *   hostname:string,
     *   expected_ipv4:?string,
     *   expected_ipv6:?string,
     *   results:list<array{
     *     resolver:string,
     *     label:string,
     *     ipv4:list<string>,
     *     ipv6:list<string>,
     *     ipv4_status:string,
     *     ipv6_status:string,
     *     ok:bool,
     *     error:?string
     *   }>
     * }
     */
    public function checkHost(array $host): array
    {
        $full = $this->checkDomainRecords(
            [
                'pattern' => (string) $host['hostname'],
                'ipv4' => $host['ipv4'] ?? null,
                'ipv6' => $host['ipv6'] ?? null,
            ],
            [],
        );

        $results = [];
        foreach ($full['resolvers'] as $resolver) {
            $ipv4 = [];
            $ipv6 = [];
            $v4Status = 'skip';
            $v6Status = 'skip';
            $error = null;
            $ok = true;
            foreach ($full['rows'] as $row) {
                if ($row['resolver'] !== $resolver) {
                    continue;
                }
                if ($row['type'] === 'A') {
                    $ipv4 = $row['seen'];
                    $v4Status = $row['ok'] ? 'match' : 'mismatch';
                    $ok = $ok && $row['ok'];
                    $error = $row['error'] ?? $error;
                }
                if ($row['type'] === 'AAAA') {
                    $ipv6 = $row['seen'];
                    $v6Status = $row['ok'] ? 'match' : 'mismatch';
                    $ok = $ok && $row['ok'];
                    $error = $row['error'] ?? $error;
                }
            }
            $results[] = [
                'resolver' => $resolver,
                'label' => $resolver,
                'ipv4' => $ipv4,
                'ipv6' => $ipv6,
                'ipv4_status' => $v4Status,
                'ipv6_status' => $v6Status,
                'ok' => $ok,
                'error' => $error,
            ];
        }

        return [
            'hostname' => $full['hostname'],
            'expected_ipv4' => isset($host['ipv4']) && $host['ipv4'] !== '' ? (string) $host['ipv4'] : null,
            'expected_ipv6' => isset($host['ipv6']) && $host['ipv6'] !== '' ? (string) $host['ipv6'] : null,
            'results' => $results,
            'rows' => $full['rows'],
            'all_ok' => $full['all_ok'],
            'ran' => $full['ran'],
        ];
    }

    /**
     * @param array<string, mixed> $domain
     * @param list<array<string, mixed>> $zoneRecords
     * @return list<array{group:string,type:string,type_code:int,name:string,expected:string,expected_label:string}>
     */
    private function buildExpectedChecks(string $hostname, array $domain, array $zoneRecords): array
    {
        $checks = [];
        $v4 = isset($domain['ipv4']) && $domain['ipv4'] !== null && $domain['ipv4'] !== ''
            ? (string) $domain['ipv4'] : null;
        $v6 = isset($domain['ipv6']) && $domain['ipv6'] !== null && $domain['ipv6'] !== ''
            ? (string) $domain['ipv6'] : null;

        if ($v4 !== null) {
            $checks[] = [
                'group' => 'dyndns',
                'type' => 'A',
                'type_code' => DnsPacket::TYPE_A,
                'name' => $hostname,
                'expected' => $v4,
                'expected_label' => 'A ' . $hostname . ' → ' . $v4,
            ];
        }
        if ($v6 !== null) {
            $checks[] = [
                'group' => 'dyndns',
                'type' => 'AAAA',
                'type_code' => DnsPacket::TYPE_AAAA,
                'name' => $hostname,
                'expected' => $v6,
                'expected_label' => 'AAAA ' . $hostname . ' → ' . $v6,
            ];
        }

        foreach ($zoneRecords as $record) {
            $type = strtoupper((string) ($record['type'] ?? ''));
            $typeCode = DnsPacket::typeFromName($type);
            if ($typeCode === null || $typeCode === DnsPacket::TYPE_ANY || $typeCode === DnsPacket::TYPE_SOA) {
                continue;
            }
            $fqdn = rtrim(strtolower((string) ($record['fqdn'] ?? '')), '.');
            if ($fqdn === '') {
                continue;
            }
            $content = trim((string) ($record['content'] ?? ''));
            if ($type === 'MX') {
                $prio = (int) ($record['priority'] ?? 10);
                $target = rtrim(strtolower($content), '.');
                $expected = $prio . ' ' . $target;
            } elseif ($type === 'CNAME' || $type === 'NS') {
                $expected = rtrim(strtolower($content), '.');
            } else {
                $expected = $content;
            }
            $checks[] = [
                'group' => 'zone',
                'type' => $type,
                'type_code' => $typeCode,
                'name' => $fqdn,
                'expected' => $expected,
                'expected_label' => $type . ' ' . $fqdn . ' → ' . $expected,
            ];
        }

        return $checks;
    }

    /**
     * @param list<string> $got
     */
    private function status(?string $expected, array $got, ?string $error): string
    {
        if ($expected === null) {
            return 'skip';
        }

        return $this->matchStatus($expected, $got, $error);
    }

    /**
     * @param list<string> $got
     */
    private function matchStatus(string $expected, array $got, ?string $error, string $type = ''): string
    {
        if ($error !== null) {
            return 'error';
        }
        if ($got === []) {
            return 'missing';
        }
        $want = $this->normalizeExpected($expected, $type);
        foreach ($got as $item) {
            if ($this->normalizeExpected($item, $type) === $want) {
                return 'match';
            }
        }

        return 'mismatch';
    }

    private function normalizeExpected(string $value, string $type): string
    {
        $value = trim($value);
        $type = strtoupper($type);
        if ($type === 'TXT') {
            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"'))
                || (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            return $value;
        }
        if ($type === 'MX') {
            if (preg_match('/^(\d+)\s+(.+)$/', $value, $m) === 1) {
                return ((int) $m[1]) . ' ' . rtrim(strtolower($m[2]), '.');
            }

            return rtrim(strtolower($value), '.');
        }
        if (in_array($type, ['A', 'AAAA'], true)) {
            return strtolower($value);
        }

        return rtrim(strtolower($value), '.');
    }

    /**
     * @param list<string> $statuses
     */
    private function aggregateStatus(array $statuses): string
    {
        if ($statuses === []) {
            return 'missing';
        }
        $counts = array_count_values($statuses);
        if (($counts['match'] ?? 0) === count($statuses)) {
            return 'match';
        }
        if (($counts['match'] ?? 0) > 0) {
            return 'partial';
        }
        if (($counts['mismatch'] ?? 0) > 0) {
            return 'mismatch';
        }
        if (($counts['error'] ?? 0) > 0) {
            return 'error';
        }

        return 'missing';
    }
}
