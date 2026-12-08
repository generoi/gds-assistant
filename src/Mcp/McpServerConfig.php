<?php

namespace GeneroWP\Assistant\Mcp;

/**
 * Declarative config for a remote MCP server.
 *
 * `auth` is one of:
 *   ['type' => 'none']
 *   ['type' => 'bearer', 'token' => '...']                 (static token)
 *   ['type' => 'bearer', 'env' => 'MY_TOKEN_ENV']          (env-backed token)
 *   ['type' => 'oauth',  'scopes' => ['read', 'write'],    (OAuth 2.1 + PKCE)
 *                        'client_id' => '...',              (optional — DCR if absent)
 *                        'client_secret' => '...']          (optional)
 */
final class McpServerConfig
{
    /** @param array<string, mixed> $auth */
    public function __construct(
        public readonly string $name,
        public readonly string $url,
        public readonly array $auth = ['type' => 'none'],
        public readonly ?string $label = null,
        public readonly bool $enabled = true,
    ) {
        if (! preg_match('/^[a-z0-9_]+$/', $name)) {
            throw new \InvalidArgumentException(
                "MCP server name must be lowercase alphanumeric + underscores: {$name}",
            );
        }
        if (! self::isValidEndpointUrl($url, checkRemoteReachability: false)) {
            throw new \InvalidArgumentException(
                "MCP server URL must be a valid https:// URL (or http:// on localhost): {$url}",
            );
        }
    }

    /**
     * Validate an MCP or OAuth endpoint URL.
     *
     * Requires https://, except http:// is permitted for local development hosts
     * (localhost, 127.0.0.1, ::1). When $checkRemoteReachability is true, also
     * enforces wp_http_validate_url() for non-localhost URLs to block private/
     * internal IPs and SSRF targets.
     */
    public static function isValidEndpointUrl(string $url, bool $checkRemoteReachability = true): bool
    {
        $url = trim($url);
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parsed = function_exists('wp_parse_url') ? wp_parse_url($url) : parse_url($url);
        if (! is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            return false;
        }

        $scheme = strtolower((string) $parsed['scheme']);
        $host = strtolower(trim((string) $parsed['host'], '[]'));
        $isLocalhost = in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        if ($scheme === 'http') {
            if (! $isLocalhost) {
                return false;
            }
        } elseif ($scheme !== 'https') {
            return false;
        }

        if (! $isLocalhost) {
            // Reject literal private/reserved IP addresses even when DNS checks are skipped.
            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    return false;
                }
            }

            if ($checkRemoteReachability && function_exists('wp_http_validate_url') && ! wp_http_validate_url($url)) {
                return false;
            }
        }

        return true;
    }

    public function displayLabel(): string
    {
        return $this->label ?? ucfirst(str_replace('_', ' ', $this->name));
    }

    public function authType(): string
    {
        return $this->auth['type'] ?? 'none';
    }
}
