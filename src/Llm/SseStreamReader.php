<?php

namespace GeneroWP\Assistant\Llm;

/**
 * Shared curl + line-buffered SSE parser used by every streaming provider
 * (Anthropic, OpenAI-compatible, Gemini). Owns the bits every provider was
 * copying verbatim:
 *
 *  - curl setup with POST + headers + body
 *  - capturing the error body on HTTP >= 400 (so it isn't fed to the line
 *    parser which would fail)
 *  - the `\n`-split state machine over chunked SSE input
 *  - parsing the standard `data: {…}` envelope
 *  - returning HTTP status + curl error for the caller's post-flight handling
 *
 * Provider-specific bits (which lines to skip, what shape each event has)
 * stay in the provider via a small {@see SseStreamReader::onEvent} callable
 * and the `lineSkipper` filter.
 */
final class SseStreamReader
{
    /** Cap buffered HTTP error body so a misbehaving upstream cannot exhaust PHP memory. */
    private const MAX_ERROR_BODY_BYTES = 65536;

    /**
     * Stream the given POST request and dispatch parsed `data:` events.
     *
     * @param  string  $url  The endpoint to POST to.
     * @param  array<int, string>  $headers  cURL HTTP headers (full `Key: value` strings).
     * @param  string  $body  Pre-encoded request body (typically `json_encode($payload)`).
     * @param  callable(array<string, mixed>): void  $onEvent  Called once per `data: {…}` JSON event with the decoded array.
     * @param  callable(string $rawLine): bool|null  $lineSkipper  Optional pre-filter: return true to drop the line (e.g. OpenAI's `data: [DONE]`). Called *after* the empty-line / non-`data:` defaults.
     * @return array{httpCode: int, errorBody: string, curlError: string}
     */
    public static function stream(
        string $url,
        array $headers,
        string $body,
        callable $onEvent,
        ?callable $lineSkipper = null,
    ): array {
        $errorBody = '';
        $lineBuffer = '';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => 120,
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (
                &$lineBuffer,
                &$errorBody,
                $onEvent,
                $lineSkipper,
            ) {
                // Non-200 responses are never SSE — buffer up to 64 KB so
                // the caller can decode the error envelope without risking OOM.
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if ($httpCode >= 400) {
                    $remaining = self::MAX_ERROR_BODY_BYTES - strlen($errorBody);
                    if ($remaining > 0) {
                        $errorBody .= substr($chunk, 0, $remaining);
                    }

                    return strlen($chunk);
                }

                self::processChunk($chunk, $lineBuffer, $onEvent, $lineSkipper);

                return strlen($chunk);
            },
        ]);

        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = (string) curl_error($ch);
        curl_close($ch);

        // Flush any trailing non-newline-terminated SSE line.
        if ($httpCode < 400 && $lineBuffer !== '') {
            self::processChunk("\n", $lineBuffer, $onEvent, $lineSkipper);
        }

        return [
            'httpCode' => $httpCode,
            'errorBody' => $errorBody,
            'curlError' => $curlError,
        ];
    }

    /**
     * Process a single chunk against a persistent line buffer, dispatching
     * any newly-completed SSE events. Extracted so unit tests can drive the
     * parser directly without standing up a real HTTP server.
     *
     *  - Empty lines, `:` comments, and `event: …` headers are dropped
     *    (standard SSE).
     *  - `$lineSkipper` (if provided) is an additional pre-filter — return
     *    true to drop. OpenAI uses this for `data: [DONE]`.
     *  - Lines that don't start with `data: ` are ignored.
     *  - The remainder is JSON-decoded; non-array decoded values are
     *    silently dropped (malformed events shouldn't crash the stream).
     *
     * @param  string  $chunk  New bytes from the wire.
     * @param  string  $lineBuffer  In-out buffer carrying a partial line across calls.
     * @param  callable(array<string, mixed>): void  $onEvent  Called per decoded event.
     * @param  callable(string): bool|null  $lineSkipper  Optional pre-filter.
     */
    public static function processChunk(
        string $chunk,
        string &$lineBuffer,
        callable $onEvent,
        ?callable $lineSkipper = null,
    ): void {
        $lineBuffer .= $chunk;
        $offset = 0;
        while (($pos = strpos($lineBuffer, "\n", $offset)) !== false) {
            $line = trim(substr($lineBuffer, $offset, $pos - $offset));
            $offset = $pos + 1;

            // Standard SSE defaults: skip empty lines, comments (`:`), and
            // `event:` headers (with or without space after colon). Providers
            // can drop additional lines (e.g. OpenAI's `data: [DONE]`) via lineSkipper.
            if ($line === '' || str_starts_with($line, ':') || str_starts_with($line, 'event:')) {
                continue;
            }
            if ($lineSkipper !== null && $lineSkipper($line)) {
                continue;
            }
            if (! str_starts_with($line, 'data:')) {
                continue;
            }

            $payload = substr($line, 5);
            if (str_starts_with($payload, ' ')) {
                $payload = substr($payload, 1);
            }

            $event = json_decode($payload, true);
            if (! is_array($event)) {
                continue;
            }
            $onEvent($event);
        }

        if ($offset > 0) {
            $lineBuffer = substr($lineBuffer, $offset);
        }
    }

    /**
     * Format a provider error message from the HTTP status + raw body. Most
     * providers return `{error: {message: ...}}`; we surface that when
     * present, fall back to a short body excerpt otherwise.
     */
    public static function describeHttpError(int $httpCode, string $body): string
    {
        $msg = "API returned HTTP {$httpCode}";
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            // Common shapes:  {error:{message}}  or  {error:{message,type}}
            if (isset($decoded['error']['message']) && is_string($decoded['error']['message'])) {
                return $msg.': '.$decoded['error']['message'];
            }
            // Gemini: error is at top-level under a different key sometimes
            if (isset($decoded['error']) && is_string($decoded['error'])) {
                return $msg.': '.$decoded['error'];
            }
        }
        if ($body !== '') {
            return $msg.': '.substr($body, 0, 300);
        }

        return $msg;
    }
}
