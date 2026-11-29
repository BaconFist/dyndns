<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Dns;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Support\Hostname;
use Baconfist\Dyndns\Support\Ip;
use Psr\Log\LoggerInterface;
use React\Datagram\Factory as DatagramFactory;
use React\Datagram\Socket as DatagramSocket;
use React\EventLoop\LoopInterface;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;
use Throwable;

/**
 * Authoritative DNS: dynamic host A/AAAA + static zone records (MX/TXT/CNAME/…).
 */
final class DnsServer
{
    public function __construct(
        private readonly Database $db,
        private readonly LoggerInterface $logger,
        private readonly int $defaultTtl = 60,
    ) {
    }

    public function listen(string $host, int $port, LoopInterface $loop): void
    {
        $address = sprintf('%s:%d', $host, $port);

        $factory = new DatagramFactory($loop);
        $factory->createServer($address)->then(
            function (DatagramSocket $server) use ($address): void {
                $this->logger->info('DNS UDP listening on {addr}', ['addr' => $address]);
                $server->on('message', function (string $message, string $peer, DatagramSocket $server): void {
                    try {
                        $response = $this->handleQuery($message);
                        if ($response !== null) {
                            $server->send($response, $peer);
                        }
                    } catch (Throwable $e) {
                        $this->logger->error('DNS UDP error: {message}', ['message' => $e->getMessage()]);
                    }
                });
            },
            function (Throwable $e) use ($address): void {
                $this->logger->error('Failed to bind DNS UDP {addr}: {message}', [
                    'addr' => $address,
                    'message' => $e->getMessage(),
                ]);
            },
        );

        try {
            $tcp = new SocketServer($address, [], $loop);
            $this->logger->info('DNS TCP listening on {addr}', ['addr' => $address]);
            $tcp->on('connection', function (ConnectionInterface $conn): void {
                $buffer = '';
                $conn->on('data', function (string $chunk) use (&$buffer, $conn): void {
                    $buffer .= $chunk;
                    while (strlen($buffer) >= 2) {
                        $len = unpack('n', substr($buffer, 0, 2))[1] ?? 0;
                        if (strlen($buffer) < 2 + $len) {
                            return;
                        }
                        $packet = substr($buffer, 2, $len);
                        $buffer = substr($buffer, 2 + $len);
                        $response = $this->handleQuery($packet);
                        if ($response !== null) {
                            $conn->write(pack('n', strlen($response)) . $response);
                        }
                    }
                });
            });
        } catch (Throwable $e) {
            $this->logger->error('Failed to bind DNS TCP {addr}: {message}', [
                'addr' => $address,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function handleQuery(string $data): ?string
    {
        $parsed = DnsPacket::parse($data);
        if ($parsed === null || $parsed['questions'] === []) {
            return null;
        }

        $question = $parsed['questions'][0];
        $name = Hostname::normalize($question['name']);
        $type = (int) $question['type'];
        $ttl = $this->settingInt('dns.ttl', $this->defaultTtl);
        $nameserver = rtrim((string) ($this->setting('dns.nameserver_hostname') ?? ''), '.');

        $zoneDomain = $this->findAuthoritativeDomain($name);
        $answers = [];
        $nameKnown = false;

        if ($zoneDomain !== null) {
            $zone = Hostname::zoneFromPattern((string) $zoneDomain['pattern']);

            // SOA / NS at zone apex
            if ($name === $zone) {
                $nameKnown = true;
                if ($type === DnsPacket::TYPE_SOA || $type === DnsPacket::TYPE_ANY) {
                    $soa = $this->soaRecord($zone, $nameserver, $ttl);
                    if ($soa !== null) {
                        $answers[] = $soa;
                    }
                }
                if (($type === DnsPacket::TYPE_NS || $type === DnsPacket::TYPE_ANY) && $nameserver !== '') {
                    $answers[] = [
                        'name' => $name,
                        'type' => DnsPacket::TYPE_NS,
                        'class' => 1,
                        'ttl' => max(300, $ttl),
                        'rdata' => DnsPacket::rdataName($nameserver),
                    ];
                }
            }

            // A/AAAA for zone apex and in-bailiwick nameserver (UI + glue targets)
            $this->appendServerAddressAnswers($answers, $nameKnown, $name, $type, $ttl, $zone, $nameserver);

            // DynDNS A/AAAA: domain row whose pattern equals the queried name
            $dyn = $this->db->fetchAll(
                'SELECT * FROM domains WHERE pattern = :h AND is_active = 1 AND pattern NOT LIKE \'*.%\'',
                ['h' => $name],
            );
            if ($dyn === []) {
                // Legacy hosts table
                $dyn = $this->db->fetchAll(
                    'SELECT ipv4, ipv6 FROM hosts WHERE hostname = :h AND is_active = 1',
                    ['h' => $name],
                );
            }
            if ($dyn !== []) {
                $nameKnown = true;
            }
            foreach ($dyn as $row) {
                if (($type === DnsPacket::TYPE_A || $type === DnsPacket::TYPE_ANY) && !empty($row['ipv4'])) {
                    $rdata = DnsPacket::rdataA((string) $row['ipv4']);
                    if ($rdata !== '') {
                        $answers[] = [
                            'name' => $name,
                            'type' => DnsPacket::TYPE_A,
                            'class' => 1,
                            'ttl' => $ttl,
                            'rdata' => $rdata,
                        ];
                    }
                }
                if (($type === DnsPacket::TYPE_AAAA || $type === DnsPacket::TYPE_ANY) && !empty($row['ipv6'])) {
                    $rdata = DnsPacket::rdataAaaa((string) $row['ipv6']);
                    if ($rdata !== '') {
                        $answers[] = [
                            'name' => $name,
                            'type' => DnsPacket::TYPE_AAAA,
                            'class' => 1,
                            'ttl' => $ttl,
                            'rdata' => $rdata,
                        ];
                    }
                }
            }

            // Static zone records
            $static = $this->db->fetchAll(
                'SELECT * FROM dns_records WHERE fqdn = :f',
                ['f' => $name],
            );
            if ($static !== []) {
                $nameKnown = true;
            }
            foreach ($static as $row) {
                $rowType = DnsPacket::typeFromName((string) $row['type']);
                if ($rowType === null) {
                    continue;
                }
                if ($type !== DnsPacket::TYPE_ANY && $type !== $rowType) {
                    continue;
                }
                $rdata = $this->encodeStaticRdata($row);
                if ($rdata === null || $rdata === '') {
                    continue;
                }
                $answers[] = [
                    'name' => $name,
                    'type' => $rowType,
                    'class' => 1,
                    'ttl' => max(60, (int) $row['ttl']),
                    'rdata' => $rdata,
                ];
            }
        } else {
            // Outside matched zones: still answer exact domain / legacy host rows
            $dyn = $this->db->fetchAll(
                'SELECT ipv4, ipv6 FROM domains WHERE pattern = :h AND is_active = 1 AND pattern NOT LIKE \'*.%\'',
                ['h' => $name],
            );
            if ($dyn === []) {
                $dyn = $this->db->fetchAll(
                    'SELECT ipv4, ipv6 FROM hosts WHERE hostname = :h AND is_active = 1',
                    ['h' => $name],
                );
            }
            if ($dyn !== []) {
                $nameKnown = true;
                foreach ($dyn as $row) {
                    if (($type === DnsPacket::TYPE_A || $type === DnsPacket::TYPE_ANY) && !empty($row['ipv4'])) {
                        $rdata = DnsPacket::rdataA((string) $row['ipv4']);
                        if ($rdata !== '') {
                            $answers[] = [
                                'name' => $name,
                                'type' => DnsPacket::TYPE_A,
                                'class' => 1,
                                'ttl' => $ttl,
                                'rdata' => $rdata,
                            ];
                        }
                    }
                    if (($type === DnsPacket::TYPE_AAAA || $type === DnsPacket::TYPE_ANY) && !empty($row['ipv6'])) {
                        $rdata = DnsPacket::rdataAaaa((string) $row['ipv6']);
                        if ($rdata !== '') {
                            $answers[] = [
                                'name' => $name,
                                'type' => DnsPacket::TYPE_AAAA,
                                'class' => 1,
                                'ttl' => $ttl,
                                'rdata' => $rdata,
                            ];
                        }
                    }
                }
            }
        }

        $aa = $zoneDomain !== null || $nameKnown;
        if ($answers !== []) {
            $rcode = 0;
        } elseif ($nameKnown) {
            $rcode = 0; // NODATA: name exists, this type does not
        } elseif ($zoneDomain !== null) {
            $rcode = 3; // NXDOMAIN in an authoritative zone
        } else {
            $rcode = 5; // REFUSED — not our zone
            $aa = false;
        }

        $authority = [];
        if ($aa && $answers === [] && $nameserver !== '' && $zoneDomain !== null) {
            $zone = Hostname::zoneFromPattern((string) $zoneDomain['pattern']);
            $soa = $this->soaRecord($zone, $nameserver, $ttl);
            if ($soa !== null) {
                $authority[] = $soa;
            }
        }

        $this->logger->debug('DNS query {name} type={type} answers={n} rcode={rcode}', [
            'name' => $name,
            'type' => DnsPacket::typeName($type),
            'n' => count($answers),
            'rcode' => $rcode,
        ]);

        return DnsPacket::buildResponse($parsed['id'], $question, $answers, $rcode, $aa, $authority);
    }

    /**
     * @return array{name:string,type:int,class:int,ttl:int,rdata:string}|null
     */
    private function soaRecord(string $zone, string $nameserver, int $ttl): ?array
    {
        if ($zone === '' || $nameserver === '') {
            return null;
        }

        return [
            'name' => $zone,
            'type' => DnsPacket::TYPE_SOA,
            'class' => 1,
            'ttl' => max(60, $ttl),
            'rdata' => DnsPacket::rdataSoa(
                $nameserver,
                'hostmaster.' . $zone,
                $this->soaSerial(),
                3600,
                600,
                86400,
                max(60, $ttl),
            ),
        ];
    }

    /**
     * Publish the server's public addresses for the zone apex and NS hostname.
     * Without this, in-bailiwick NS (e.g. dd.example.com NS dd.example.com) has no A target.
     *
     * @param list<array{name:string,type:int,class:int,ttl:int,rdata:string}> $answers
     */
    private function appendServerAddressAnswers(
        array &$answers,
        bool &$nameKnown,
        string $name,
        int $type,
        int $ttl,
        string $zone,
        string $nameserver,
    ): void {
        $serve = $name === $zone
            || ($nameserver !== '' && $name === $nameserver);
        if (!$serve) {
            return;
        }

        $publicV4 = trim((string) ($this->setting('dns.public_ip') ?? ''));
        $publicV6 = trim((string) ($this->setting('dns.public_ipv6') ?? ''));
        $added = false;

        if (($type === DnsPacket::TYPE_A || $type === DnsPacket::TYPE_ANY) && $publicV4 !== '' && Ip::isValidV4($publicV4)) {
            $rdata = DnsPacket::rdataA($publicV4);
            if ($rdata !== '') {
                $answers[] = [
                    'name' => $name,
                    'type' => DnsPacket::TYPE_A,
                    'class' => 1,
                    'ttl' => max(60, $ttl),
                    'rdata' => $rdata,
                ];
                $added = true;
            }
        }
        if (($type === DnsPacket::TYPE_AAAA || $type === DnsPacket::TYPE_ANY) && $publicV6 !== '' && Ip::isValidV6($publicV6)) {
            $rdata = DnsPacket::rdataAaaa($publicV6);
            if ($rdata !== '') {
                $answers[] = [
                    'name' => $name,
                    'type' => DnsPacket::TYPE_AAAA,
                    'class' => 1,
                    'ttl' => max(60, $ttl),
                    'rdata' => $rdata,
                ];
                $added = true;
            }
        }
        if ($added) {
            $nameKnown = true;
        }
    }

    /**
     * Authority comes from admin allowed wildcards (*.d.example.com → zone d.example.com).
     * Falls back to exact user domains for legacy rows.
     *
     * @return array{pattern:string}|null
     */
    private function findAuthoritativeDomain(string $name): ?array
    {
        $best = null;
        $bestLen = -1;

        $patterns = $this->db->fetchAll(
            "SELECT pattern FROM allowed_patterns WHERE is_active = 1",
        );
        foreach ($patterns as $row) {
            $zone = Hostname::zoneFromPattern((string) $row['pattern']);
            if ($zone === '' ) {
                continue;
            }
            if ($name === $zone || str_ends_with($name, '.' . $zone)) {
                $len = strlen($zone);
                if ($len > $bestLen) {
                    $best = ['pattern' => $zone];
                    $bestLen = $len;
                }
            }
        }

        if ($best !== null) {
            return $best;
        }

        $domains = $this->db->fetchAll(
            "SELECT pattern FROM domains WHERE is_active = 1 AND pattern NOT LIKE '*.%'",
        );
        foreach ($domains as $domain) {
            $zone = Hostname::zoneFromPattern((string) $domain['pattern']);
            if ($name === $zone || str_ends_with($name, '.' . $zone)) {
                $len = strlen($zone);
                if ($len > $bestLen) {
                    $best = ['pattern' => $zone];
                    $bestLen = $len;
                }
            }
        }

        return $best;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function encodeStaticRdata(array $row): ?string
    {
        $type = strtoupper((string) $row['type']);
        $content = (string) $row['content'];

        return match ($type) {
            'A' => DnsPacket::rdataA($content),
            'AAAA' => DnsPacket::rdataAaaa($content),
            'NS', 'CNAME' => DnsPacket::rdataName($content),
            'MX' => DnsPacket::rdataMx((int) ($row['priority'] ?? 10), $content),
            'TXT' => DnsPacket::rdataTxt($content),
            default => null,
        };
    }

    private function setting(string $key): ?string
    {
        $row = $this->db->fetchOne('SELECT value FROM settings WHERE key = :k', ['k' => $key]);

        return $row['value'] ?? null;
    }

    private function settingInt(string $key, int $default): int
    {
        $v = $this->setting($key);
        if ($v === null || $v === '' || !is_numeric($v)) {
            return $default;
        }

        return (int) $v;
    }

    private function soaSerial(): int
    {
        return (int) gmdate('YmdH');
    }
}
