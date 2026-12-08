<?php

namespace GeneroWP\Assistant\Llm;

/**
 * Safe remote image fetcher used by providers that must inline URL images
 * (Anthropic, Gemini). Enforces SSRF protection (wp_safe_remote_get +
 * wp_http_validate_url), bounded timeouts, redirect caps, 5 MB max size,
 * and actual MIME verification via finfo.
 */
final class SafeImageFetcher
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const ALLOWED_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /**
     * Validate and fetch a remote image URL, returning base64-encoded bytes
     * and verified MIME type, or null if invalid/unsafe/unreachable.
     *
     * @return array{media_type: string, data: string}|null
     */
    public static function fetch(string $url): ?array
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if (function_exists('wp_http_validate_url') && ! wp_http_validate_url($url)) {
            return null;
        }

        $response = wp_safe_remote_get($url, [
            'timeout' => 10,
            'redirection' => 3,
            'limit_response_size' => self::MAX_BYTES,
        ]);

        if (is_wp_error($response)) {
            return null;
        }

        if (wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $body = wp_remote_retrieve_body($response);
        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mediaType = $finfo->buffer($body);
        if (! is_string($mediaType) || ! in_array($mediaType, self::ALLOWED_TYPES, true)) {
            return null;
        }

        return [
            'media_type' => $mediaType,
            'data' => base64_encode($body),
        ];
    }
}
