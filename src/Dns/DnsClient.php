<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Dns;

/**
 * Minimal UDP DNS client for propagation / delegation checks against arbitrary resolvers.
 */
final class DnsClient
{
    /**
     * @return list<string> Answer RDATA as display strings (IPs, hostnames, TXT, "prio target" for MX)
     */
    public function query(string $resolverIp, string $hostname, int $type, float $timeoutSeconds = 2.0): array
    {
        $hostname = rtrim(strtolower($hostname), '.');
        $id = random_int(0, 0xFFFF);
        $packet = $this->buildQuery($id, $hostname, $type);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            'udp://' . $this->bracketHost($resolverIp) . ':53',
            $errno,
            $errstr,
            $timeoutSeconds,
        );
        if ($socket === false) {
            throw new \RuntimeException($errstr !== '' ? $errstr : 'UDP connect failed');
        }

        stream_set_timeout(
            $socket,
            (int) floor($timeoutSeconds),
            (int) (($timeoutSeconds - floor($timeoutSeconds)) * 1_000_000),
        );
        fwrite($socket, $packet);
        $response = fread($socket, 4096);
        fclose($socket);

        if ($response === false || $response === '') {
            throw new \RuntimeException('No response / timeout');
        }

        return $this->extractAnswers($response, $id, $type);
    }

    private function bracketHost(string $ip): string
    {
        return str_contains($ip, ':') && !str_starts_with($ip, '[') ? '[' . $ip . ']' : $ip;
    }

    private function buildQuery(int $id, string $name, int $type): string
    {
        $header = pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0); // RD=1

        return $header . DnsPacket::encodeName($name) . pack('nn', $type, 1);
    }

    /**
     * @return list<string>
     */
    private function extractAnswers(string $data, int $expectedId, int $wantedType): array
    {
        if (strlen($data) < 12) {
            return [];
        }
        $header = unpack('nid/nflags/nqdcount/nancount/nnscount/narcount', substr($data, 0, 12));
        if ($header === false || (int) $header['id'] !== $expectedId) {
            return [];
        }

        $offset = 12;
        for ($i = 0; $i < $header['qdcount']; $i++) {
            if (DnsPacket::decodeName($data, $offset) === null || $offset + 4 > strlen($data)) {
                return [];
            }
            $offset += 4;
        }

        $values = [];
        $total = $header['ancount'] + $header['nscount'] + $header['arcount'];
        for ($i = 0; $i < $total; $i++) {
            if (DnsPacket::decodeName($data, $offset) === null || $offset + 10 > strlen($data)) {
                break;
            }
            $meta = unpack('ntype/nclass/Nttl/nrdlength', substr($data, $offset, 10));
            $offset += 10;
            if ($meta === false || $offset + $meta['rdlength'] > strlen($data)) {
                break;
            }
            $rdataOffset = $offset;
            $rdata = substr($data, $offset, $meta['rdlength']);
            $offset += $meta['rdlength'];

            if ((int) $meta['type'] !== $wantedType) {
                continue;
            }

            $parsed = $this->formatRdata($data, $rdataOffset, $rdata, $wantedType);
            if ($parsed !== null && $parsed !== '') {
                $values[] = $parsed;
            }
        }

        return array_values(array_unique($values));
    }

    private function formatRdata(string $packet, int $rdataOffset, string $rdata, int $type): ?string
    {
        if ($type === DnsPacket::TYPE_A && strlen($rdata) === 4) {
            $ip = inet_ntop($rdata);

            return $ip !== false ? $ip : null;
        }
        if ($type === DnsPacket::TYPE_AAAA && strlen($rdata) === 16) {
            $ip = inet_ntop($rdata);

            return $ip !== false ? $ip : null;
        }
        if ($type === DnsPacket::TYPE_NS || $type === DnsPacket::TYPE_CNAME) {
            $nameOff = $rdataOffset;
            $name = DnsPacket::decodeName($packet, $nameOff);

            return $name !== null && $name !== '' ? rtrim(strtolower($name), '.') : null;
        }
        if ($type === DnsPacket::TYPE_MX) {
            if (strlen($rdata) < 3) {
                return null;
            }
            $prio = unpack('n', substr($rdata, 0, 2));
            $nameOff = $rdataOffset + 2;
            $name = DnsPacket::decodeName($packet, $nameOff);
            if ($prio === false || $name === null || $name === '') {
                return null;
            }

            return ((int) $prio[1]) . ' ' . rtrim(strtolower($name), '.');
        }
        if ($type === DnsPacket::TYPE_TXT) {
            return $this->decodeTxt($rdata);
        }

        return null;
    }

    private function decodeTxt(string $rdata): ?string
    {
        $parts = [];
        $i = 0;
        $len = strlen($rdata);
        while ($i < $len) {
            $chunkLen = ord($rdata[$i]);
            $i++;
            if ($i + $chunkLen > $len) {
                break;
            }
            $parts[] = substr($rdata, $i, $chunkLen);
            $i += $chunkLen;
        }
        if ($parts === []) {
            return null;
        }

        return implode('', $parts);
    }
}
