<?php
// NFR-07 -- 120 requests/min per user, 10 for payments, then 429

class RateLimiter
{
    public static function hit($userId, $bucket = 'general')
    {
        if ($bucket == 'payment') {
            $limit = Env::int('RATE_LIMIT_PAYMENT', 10);
        } else {
            $limit = Env::int('RATE_LIMIT_GENERAL', 120);
        }

        // 1 row per user, per bucket, per minute
        $minute = date('Y-m-d H:i:00');
        DB::run('INSERT INTO rate_limits (user_id, bucket, window_start, request_count) VALUES (?, ?, ?, 1)
                 ON DUPLICATE KEY UPDATE request_count = request_count + 1', [$userId, $bucket, $minute]);

        $row = DB::one('SELECT request_count FROM rate_limits WHERE user_id = ? AND bucket = ? AND window_start = ?',
            [$userId, $bucket, $minute]);
        $count = (int) $row['request_count'];
        $remaining = max(0, $limit - $count);

        if ($count > $limit) {
            $wait = 60 - (int) date('s');
            throw new ApiError(429, 'RATE_LIMITED', "Too many requests. Try again in $wait seconds.", null, [
                'Retry-After' => $wait,
                'X-RateLimit-Limit' => $limit,
                'X-RateLimit-Remaining' => 0,
            ]);
        }

        header("X-RateLimit-Limit: $limit");
        header("X-RateLimit-Remaining: $remaining");
    }
}
