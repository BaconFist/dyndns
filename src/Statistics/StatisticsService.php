<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Statistics;

use Baconfist\Dyndns\Database\Database;

/**
 * Dashboard / statistics aggregations.
 */
final class StatisticsService
{
    public function __construct(
        private readonly Database $db,
        private readonly string $logFile = '',
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboard(?int $userId, bool $isAdmin): array
    {
        $params = $isAdmin ? [] : ['uid' => $userId];
        $userAnd = $isAdmin ? '' : ' AND user_id = :uid';
        $domainFilter = " pattern NOT LIKE '*.%'";
        $domainWhere = $isAdmin
            ? ' WHERE ' . $domainFilter
            : ' WHERE user_id = :uid AND ' . $domainFilter;

        $domains = (int) ($this->db->fetchOne(
            'SELECT COUNT(*) AS c FROM domains' . $domainWhere,
            $params,
        )['c'] ?? 0);

        $updates24h = (int) ($this->db->fetchOne(
            'SELECT COUNT(*) AS c FROM update_logs WHERE created_at >= datetime(\'now\', \'-1 day\')' . $userAnd,
            $params,
        )['c'] ?? 0);

        $errors24h = (int) ($this->db->fetchOne(
            'SELECT COUNT(*) AS c FROM update_logs WHERE status = \'error\' AND created_at >= datetime(\'now\', \'-1 day\')' . $userAnd,
            $params,
        )['c'] ?? 0);

        $recent = $this->db->fetchAll(
            'SELECT * FROM update_logs'
            . ($isAdmin ? '' : ' WHERE user_id = :uid')
            . ' ORDER BY created_at DESC LIMIT 15',
            $params,
        );

        $candidates = $this->db->fetchAll(
            'SELECT pattern AS hostname, ipv4, ipv6, last_update_at FROM domains'
            . $domainWhere
            . ' ORDER BY CASE WHEN last_update_at IS NULL THEN 0 ELSE 1 END, last_update_at ASC LIMIT 50',
            $params,
        );
        $stale = [];
        $threshold = time() - 7 * 86400;
        foreach ($candidates as $row) {
            if ($row['last_update_at'] === null || strtotime($row['last_update_at'] . ' UTC') < $threshold) {
                $stale[] = $row;
            }
            if (count($stale) >= 10) {
                break;
            }
        }

        $perDay = $this->db->fetchAll(
            'SELECT date(created_at) AS day, COUNT(*) AS total,
                    SUM(CASE WHEN status = \'error\' THEN 1 ELSE 0 END) AS errors
             FROM update_logs
             WHERE created_at >= datetime(\'now\', \'-14 day\')' . $userAnd . '
             GROUP BY date(created_at) ORDER BY day',
            $params,
        );

        return [
            'hosts' => $domains, // alias for older UI
            'domains' => $domains,
            'updates_24h' => $updates24h,
            'errors_24h' => $errors24h,
            'recent_updates' => $recent,
            'stale_hosts' => $stale,
            'updates_per_day' => $perDay,
            'users' => $isAdmin
                ? (int) ($this->db->fetchOne('SELECT COUNT(*) AS c FROM users')['c'] ?? 0)
                : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function updateLogs(?int $userId, bool $isAdmin, string $search = '', string $status = '', int $limit = 200): array
    {
        $where = [];
        $params = [];
        if (!$isAdmin) {
            $where[] = 'user_id = :uid';
            $params['uid'] = $userId;
        }
        $search = trim($search);
        if ($search !== '') {
            $where[] = '(hostname LIKE :q OR message LIKE :q OR client_ip LIKE :q)';
            $params['q'] = '%' . $search . '%';
        }
        $status = trim($status);
        if ($status !== '') {
            $where[] = 'status = :status';
            $params['status'] = $status;
        }
        $sql = 'SELECT * FROM update_logs';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . max(1, min(500, $limit));

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * @return list<string>
     */
    public function availableLogStatuses(?int $userId, bool $isAdmin): array
    {
        $sql = 'SELECT DISTINCT status FROM update_logs';
        $params = [];
        if (!$isAdmin) {
            $sql .= ' WHERE user_id = :uid';
            $params['uid'] = $userId;
        }
        $sql .= ' ORDER BY status ASC';

        return array_values(array_filter(array_map(
            static fn (array $row): string => trim((string) ($row['status'] ?? '')),
            $this->db->fetchAll($sql, $params),
        ), static fn (string $status): bool => $status !== ''));
    }

    /**
     * Same stream as `docker compose logs`: Monolog lines from the rotating app log.
     *
     * @return list<array{created_at:string,level:string,message:string,raw:string}>
     */
    public function systemLogs(string $search = '', string $level = '', int $limit = 300): array
    {
        $limit = max(1, min(1000, $limit));
        $wanted = [];
        foreach ($this->logFiles() as $file) {
            foreach ($this->tailLines($file, $limit) as $line) {
                $parsed = $this->parseLogLine($line);
                if ($parsed === null) {
                    continue;
                }
                $wanted[] = $parsed;
            }
        }
        usort(
            $wanted,
            static fn (array $a, array $b): int => strcmp((string) $b['created_at'], (string) $a['created_at']),
        );

        $search = trim($search);
        $level = strtoupper(trim($level));
        $out = [];
        foreach ($wanted as $row) {
            if ($level !== '' && $row['level'] !== $level) {
                continue;
            }
            if ($search !== '' && !str_contains(strtolower($row['message'] . ' ' . $row['raw']), strtolower($search))) {
                continue;
            }
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    public function availableSystemLevels(): array
    {
        $levels = [];
        foreach ($this->systemLogs('', '', 500) as $row) {
            $levels[$row['level']] = true;
        }
        $order = ['DEBUG' => 0, 'INFO' => 1, 'NOTICE' => 2, 'WARNING' => 3, 'ERROR' => 4, 'CRITICAL' => 5, 'ALERT' => 6, 'EMERGENCY' => 7];
        $keys = array_keys($levels);
        usort($keys, static fn (string $a, string $b): int => ($order[$a] ?? 99) <=> ($order[$b] ?? 99));

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function logFiles(): array
    {
        if ($this->logFile === '') {
            return [];
        }
        $dir = dirname($this->logFile);
        $base = basename($this->logFile);
        $stem = pathinfo($base, PATHINFO_FILENAME);
        $ext = pathinfo($base, PATHINFO_EXTENSION);
        $pattern = $dir . '/' . $stem . '-*.' . ($ext !== '' ? $ext : 'log');
        $files = glob($pattern) ?: [];
        if (is_file($this->logFile)) {
            $files[] = $this->logFile;
        }
        $files = array_values(array_unique($files));
        usort($files, static fn (string $a, string $b): int => filemtime($a) <=> filemtime($b));

        return $files;
    }

    /**
     * @return list<string>
     */
    private function tailLines(string $path, int $maxLines): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return [];
        }
        $buffer = '';
        $lines = [];
        fseek($handle, 0, SEEK_END);
        $pos = ftell($handle);
        while ($pos > 0 && count($lines) <= $maxLines) {
            $read = min(4096, $pos);
            $pos -= $read;
            fseek($handle, $pos);
            $buffer = fread($handle, $read) . $buffer;
            $parts = preg_split("/\r\n|\n|\r/", $buffer) ?: [];
            $buffer = array_shift($parts) ?? '';
            foreach (array_reverse($parts) as $line) {
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
        }
        if ($buffer !== '') {
            $lines[] = $buffer;
        }
        fclose($handle);

        return array_reverse(array_slice($lines, 0, $maxLines));
    }

    /**
     * @return array{created_at:string,level:string,message:string,raw:string}|null
     */
    private function parseLogLine(string $line): ?array
    {
        $line = trim($line);
        if ($line === '') {
            return null;
        }
        if (preg_match('/^\[(.+?)\]\s+\S+\.([A-Z]+):\s+(.*)$/', $line, $m) !== 1) {
            return [
                'created_at' => '',
                'level' => 'INFO',
                'message' => $line,
                'raw' => $line,
            ];
        }
        $message = rtrim($m[3]);
        $message = preg_replace('/\s+\{\}\s*$/', '', $message) ?? $message;
        $message = preg_replace('/\s+\[\]\s*$/', '', $message) ?? $message;

        return [
            'created_at' => $m[1],
            'level' => $m[2],
            'message' => $message,
            'raw' => $line,
        ];
    }
}
