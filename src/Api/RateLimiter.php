<?php

namespace GeneroWP\Assistant\Api;

class RateLimiter
{
    /**
     * Check if the user is within rate limits.
     *
     * @return true|\WP_Error True if allowed, WP_Error if rate limited.
     */
    public static function check(int $userId): true|\WP_Error
    {
        $config = apply_filters('gds-assistant/rate_limit', [
            'requests' => 60,
            'window' => 300, // 5 minutes
        ]);

        $key = "gds_assistant_rate_{$userId}";
        $window = max(1, (int) ($config['window'] ?? 300));
        $limit = max(1, (int) ($config['requests'] ?? 60));
        $now = time();

        $stored = get_transient($key);

        // Normalize legacy scalar counter or expired window into a fixed-window record.
        if (is_array($stored) && isset($stored['count'], $stored['expires_at'])) {
            $count = (int) $stored['count'];
            $expiresAt = (int) $stored['expires_at'];
        } elseif ($stored !== false && is_numeric($stored)) {
            $count = (int) $stored;
            $expiresAt = $now + $window;
        } else {
            $count = 0;
            $expiresAt = 0;
        }

        if ($count === 0 || $expiresAt <= $now) {
            set_transient($key, ['count' => 1, 'expires_at' => $now + $window], $window);

            return true;
        }

        if ($count >= $limit) {
            return new \WP_Error(
                'rate_limited',
                sprintf(
                    'Rate limit exceeded: %d requests per %d seconds. Please wait.',
                    $limit,
                    $window,
                ),
                ['status' => 429],
            );
        }

        // Preserve the original window expiry (fixed window, not sliding lockout).
        $remaining = max(1, $expiresAt - $now);
        set_transient($key, ['count' => $count + 1, 'expires_at' => $expiresAt], $remaining);

        return true;
    }
}
