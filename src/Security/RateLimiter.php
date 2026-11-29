<?php

declare(strict_types=1);

namespace Baconfist\Dyndns\Security;

use Baconfist\Dyndns\Database\Database;
use Baconfist\Dyndns\Support\AppError;

/**
 * Simple fixed-window rate limiter persisted in SQLite.
 */
final class RateLimiter
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @throws AppError
     */
    public function hit(string $bucketKey, int $maxHits, int $windowSeconds): void
    {
        $now = time();
        $row = $this->db->fetchOne(
            'SELECT * FROM rate_limits WHERE bucket_key = :k',
            ['k' => $bucketKey],
        );

        if ($row === null) {
            $this->db->query(
                'INSERT INTO rate_limits (bucket_key, hits, window_start, updated_at)
                 VALUES (:k, 1, :ws, datetime(\'now\'))',
                ['k' => $bucketKey, 'ws' => gmdate('Y-m-d H:i:s', $now)],
            );

            return;
        }

        $windowStart = strtotime($row['window_start'] . ' UTC') ?: $now;
        if ($now - $windowStart >= $windowSeconds) {
            $this->db->query(
                'UPDATE rate_limits SET hits = 1, window_start = :ws, updated_at = datetime(\'now\') WHERE bucket_key = :k',
                ['ws' => gmdate('Y-m-d H:i:s', $now), 'k' => $bucketKey],
            );

            return;
        }

        $hits = (int) $row['hits'] + 1;
        if ($hits > $maxHits) {
            $retry = max(1, $windowSeconds - ($now - $windowStart));
            throw AppError::create(
                'security.rate_limited',
                'Too many requests — try again in {seconds} seconds',
                ['seconds' => (string) $retry],
                [
                    'Wait for the window to reset',
                    'Check that clients are not retrying in a tight loop',
                ],
                429,
            );
        }

        $this->db->query(
            'UPDATE rate_limits SET hits = :h, updated_at = datetime(\'now\') WHERE bucket_key = :k',
            ['h' => $hits, 'k' => $bucketKey],
        );
    }

    public function gc(int $olderThanSeconds = 86400): void
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - $olderThanSeconds);
        $this->db->query(
            'DELETE FROM rate_limits WHERE updated_at < :c',
            ['c' => $cutoff],
        );
    }
}
