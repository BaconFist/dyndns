<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Dns;

/**
 * Minimal DNS message encoder/decoder for authoritative A/AAAA/SOA/NS answers.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc1035
 */
final class DnsPacket
{
    /**
     * @return array{id:int,flags:int,questions:list<array{name:string,type:int,class:int}>}|null
     */
    public static function parse(string $data): ?array
    {
        if (strlen($data) < 12) {
            return null;
        }

        $header = unpack('nid/nflags/nqdcount/nancount/nnscount/narcount', substr($data, 0, 12));
        if ($header === false) {
            return null;
        }

        $offset = 12;
        $questions = [];
        for ($i = 0; $i < $header['qdcount']; $i++) {
            $name = self::decodeName($data, $offset);
            if ($name === null || $offset + 4 > strlen($data)) {
                return null;
            }
            $meta = unpack('ntype/nclass', substr($data, $offset, 4));
            $offset += 4;
            if ($meta === false) {
                return null;
            }
            $questions[] = [
                'name' => $name,
                'type' => $meta['type'],
                'class' => $meta['class'],
            ];
        }

        return [
            'id' => $header['id'],
            'flags' => $header['flags'],
            'questions' => $questions,
        ];
    }

    /**
     * @param list<array{name:string,type:int,class:int,ttl:int,rdata:string}> $answers
     * @param list<array{name:string,type:int,class:int,ttl:int,rdata:string}> $authority
     */
    public static function buildResponse(
        int $id,
        array $question,
        array $answers,
        int $rcode = 0,
        bool $aa = true,
        array $authority = [],
    ): string {
        $flags = 0x8000; // QR=response
        if ($aa) {
            $flags |= 0x0400;
        }
        $flags |= ($rcode & 0xF);

        $header = pack(
            'nnnnnn',
            $id,
            $flags,
            1,
            count($answers),
            count($authority),
            0,
        );

        $body = self::encodeName($question['name'])
            . pack('nn', $question['type'], $question['class']);

        foreach (array_merge($answers, $authority) as $record) {
            $body .= self::encodeName($record['name'])
                . pack('nnNn', $record['type'], $record['class'], $record['ttl'], strlen($record['rdata']))
                . $record['rdata'];
        }

        return $header . $body;
    }

    public static function encodeName(string $name): string
    {
        $name = rtrim(strtolower($name), '.');
        if ($name === '') {
            return "\0";
        }
        $out = '';
        foreach (explode('.', $name) as $label) {
            $out .= chr(strlen($label)) . $label;
        }

        return $out . "\0";
    }

    public static function decodeName(string $data, int &$offset): ?string
    {
        $labels = [];
        $jumped = false;
        $max = strlen($data);
        $pos = $offset;
        $hops = 0;

        while ($pos < $max && $hops < 20) {
            $hops++;
            $len = ord($data[$pos]);
            if ($len === 0) {
                if (!$jumped) {
                    $offset = $pos + 1;
                }
                break;
            }
            // Compression pointer — advance $offset only for the first jump
            if (($len & 0xC0) === 0xC0) {
                if ($pos + 1 >= $max) {
                    return null;
                }
                $pointer = (($len & 0x3F) << 8) | ord($data[$pos + 1]);
                if (!$jumped) {
                    $offset = $pos + 2;
                    $jumped = true;
                }
                $pos = $pointer;
                continue;
            }
            $pos++;
            if ($pos + $len > $max) {
                return null;
            }
            $labels[] = substr($data, $pos, $len);
            $pos += $len;
            if (!$jumped) {
                $offset = $pos;
            }
        }

        if ($labels === [] && !$jumped && $offset === $pos) {
            return null;
        }

        return strtolower(implode('.', $labels));
    }

    public static function rdataA(string $ipv4): string
    {
        return inet_pton($ipv4) ?: '';
    }

    public static function rdataAaaa(string $ipv6): string
    {
        return inet_pton($ipv6) ?: '';
    }

    public static function rdataName(string $hostname): string
    {
        return self::encodeName($hostname);
    }

    public static function rdataMx(int $priority, string $hostname): string
    {
        return pack('n', $priority & 0xFFFF) . self::encodeName($hostname);
    }

    public static function rdataTxt(string $text): string
    {
        // Split into ≤255-byte character-strings
        $out = '';
        $bytes = $text;
        while ($bytes !== '') {
            $chunk = substr($bytes, 0, 255);
            $bytes = substr($bytes, strlen($chunk));
            $out .= chr(strlen($chunk)) . $chunk;
        }

        return $out !== '' ? $out : "\0";
    }

    public static function rdataSoa(
        string $mname,
        string $rname,
        int $serial,
        int $refresh,
        int $retry,
        int $expire,
        int $minimum,
    ): string {
        return self::encodeName($mname)
            . self::encodeName($rname)
            . pack('NNNNN', $serial, $refresh, $retry, $expire, $minimum);
    }

    public static function typeName(int $type): string
    {
        return match ($type) {
            self::TYPE_A => 'A',
            self::TYPE_NS => 'NS',
            self::TYPE_CNAME => 'CNAME',
            self::TYPE_SOA => 'SOA',
            self::TYPE_MX => 'MX',
            self::TYPE_TXT => 'TXT',
            self::TYPE_AAAA => 'AAAA',
            self::TYPE_ANY => 'ANY',
            default => (string) $type,
        };
    }

    public static function typeFromName(string $name): ?int
    {
        return match (strtoupper($name)) {
            'A' => self::TYPE_A,
            'NS' => self::TYPE_NS,
            'CNAME' => self::TYPE_CNAME,
            'SOA' => self::TYPE_SOA,
            'MX' => self::TYPE_MX,
            'TXT' => self::TYPE_TXT,
            'AAAA' => self::TYPE_AAAA,
            'ANY' => self::TYPE_ANY,
            default => null,
        };
    }

    /** DNS TYPE constants */
    public const TYPE_A = 1;
    public const TYPE_NS = 2;
    public const TYPE_CNAME = 5;
    public const TYPE_SOA = 6;
    public const TYPE_MX = 15;
    public const TYPE_TXT = 16;
    public const TYPE_AAAA = 28;
    public const TYPE_ANY = 255;
}
