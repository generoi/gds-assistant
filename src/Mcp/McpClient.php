<?php

namespace GeneroWP\Assistant\Mcp;

/**
 * Minimal MCP client over the "Streamable HTTP" transport (2025-03-26 spec).
 *
 * Scope is what gds-assistant needs: `tools/list` and `tools/call`. Each call
 * runs a fresh initialize → request lifecycle, so we don't need to persist a
 * session across PHP requests (a limitation, but fine for listing and one-shot
 * tool calls; the `Mcp-Session-Id` header is still honored within a single
 * McpClient instance in case the server requires it).
 *
 * Responses may arrive as a single JSON object (Content-Type: application/json)
 * OR as a text/event-stream with one or more `message` events. We parse both.
 */
class McpClient
{
    private const PROTOCOL_VERSION = '2025-03-26';

    private ?string $sessionId = null;

    private bool $initialized = false;

    private int $requestId = 0;

    public function __construct(
        private readonly McpServerConfig $server,
        private readonly AuthStrategyInterface $auth,
    ) {}

    /** @return array<int, array{name: string, description?: string, inputSchema?: array<string, mixed>, annotations?: array<string, mixed>}>|\WP_Error */
    public function listTools(int $timeout = 8): array|\WP_Error
    {
        $init = $this->initialize($timeout);
        if (is_wp_error($init)) {
            return $init;
        }

        $tools = [];
        $cursor = null;
        for ($page = 0; $page < 20; $page++) {
            $params = $cursor !== null ? ['cursor' => $cursor] : (object) [];
            $result = $this->request('tools/list', $params, $timeout);
            if (is_wp_error($result)) {
                return $result;
            }
            $pageTools = $result['tools'] ?? [];
            if (is_array($pageTools)) {
                array_push($tools, ...$pageTools);
            }
            $nextCursor = $result['nextCursor'] ?? null;
            if (! is_string($nextCursor) || $nextCursor === '') {
                break;
            }
            $cursor = $nextCursor;
        }

        return $tools;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return mixed|\WP_Error Tool result content (already unwrapped)
     */
    public function callTool(string $name, array $arguments, int $timeout = 30): mixed
    {
        $init = $this->initialize($timeout);
        if (is_wp_error($init)) {
            return $init;
        }

        $result = $this->request('tools/call', [
            'name' => $name,
            'arguments' => empty($arguments) ? (object) [] : $arguments,
        ], $timeout);
        if (is_wp_error($result)) {
            return $result;
        }

        if (! empty($result['isError'])) {
            $text = self::extractText($result['content'] ?? []);

            return new \WP_Error('mcp_tool_error', $text ?: 'MCP tool returned an error');
        }

        // For gds-assistant the LLM just needs readable output. Prefer text
        // content blocks; fall back to the raw structure if the server returns
        // something else (resource refs, images, etc.).
        $text = self::extractText($result['content'] ?? []);
        if ($text !== null) {
            return $text;
        }

        return $result['content'] ?? $result;
    }

    /* ------------------------------ Internals ------------------------------ */

    private function initialize(int $timeout = 30): bool|\WP_Error
    {
        if ($this->initialized) {
            return true;
        }

        if (! $this->auth->isAuthenticated()) {
            return new \WP_Error(
                'mcp_not_authenticated',
                "MCP server '{$this->server->name}' is not connected. Authorize it from the AI Assistant settings.",
            );
        }

        $result = $this->request('initialize', [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'capabilities' => (object) [],
            'clientInfo' => [
                'name' => 'gds-assistant',
                'version' => '1.0',
            ],
        ], $timeout);
        if (is_wp_error($result)) {
            return $result;
        }

        // Spec requires the client to send `notifications/initialized` after
        // the handshake. It's a notification (no id, no response expected).
        $this->notify('notifications/initialized', null, $timeout);
        $this->initialized = true;

        return true;
    }

    /** @return array<string, mixed>|\WP_Error */
    private function request(string $method, mixed $params, int $timeout = 30): array|\WP_Error
    {
        $requestId = ++$this->requestId;
        $payload = [
            'jsonrpc' => '2.0',
            'id' => $requestId,
            'method' => $method,
        ];
        if ($params !== null) {
            $payload['params'] = $params;
        }

        $response = $this->post($payload, $timeout);
        if (is_wp_error($response)) {
            return $response;
        }

        // Retry once on 401 if the auth strategy can recover (e.g. OAuth refresh).
        $code = wp_remote_retrieve_response_code($response);
        if ($code === 401 && $this->auth->handleUnauthorized()) {
            $response = $this->post($payload, $timeout);
            if (is_wp_error($response)) {
                return $response;
            }
            $code = wp_remote_retrieve_response_code($response);
        }

        // If a pooled session expired (404 per Streamable HTTP spec), drop the
        // session state so the next call re-initializes cleanly.
        if ($code === 404 && $this->sessionId !== null) {
            $this->sessionId = null;
            $this->initialized = false;
        }

        if ($code >= 400) {
            return new \WP_Error(
                'mcp_http_error',
                "MCP server {$this->server->name} returned HTTP {$code}: ".wp_remote_retrieve_body($response),
            );
        }

        // Capture session id if the server issued one during initialize.
        $sessionId = self::scalarHeader($response, 'mcp-session-id');
        if ($sessionId !== '') {
            $this->sessionId = $sessionId;
        }

        $message = $this->parseJsonRpcResponse($response, $requestId);
        if (is_wp_error($message)) {
            return $message;
        }

        if (isset($message['error'])) {
            $err = $message['error'];
            $msg = $err['message'] ?? 'unknown error';
            $code = $err['code'] ?? 'mcp_error';

            return new \WP_Error('mcp_rpc_error', "MCP error ({$code}): {$msg}");
        }

        return $message['result'] ?? [];
    }

    private function notify(string $method, mixed $params = null, int $timeout = 30): void
    {
        $payload = ['jsonrpc' => '2.0', 'method' => $method];
        if ($params !== null) {
            $payload['params'] = $params;
        }
        // Notifications get 202 Accepted with no body; we fire-and-forget.
        $this->post($payload, $timeout);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|\WP_Error
     */
    private function post(array $payload, int $timeout = 30): array|\WP_Error
    {
        if (! McpServerConfig::isValidEndpointUrl($this->server->url)) {
            return new \WP_Error('mcp_unsafe_url', "MCP server '{$this->server->name}' URL is invalid or unsafe.");
        }

        $headers = array_merge([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ], $this->auth->headers());

        if ($this->sessionId) {
            $headers['Mcp-Session-Id'] = $this->sessionId;
        }

        return wp_safe_remote_post($this->server->url, [
            'timeout' => $timeout,
            'headers' => $headers,
            'body' => wp_json_encode($payload),
        ]);
    }

    /**
     * Parse a JSON-RPC response that may arrive as either a JSON object or
     * an SSE stream. For SSE we match the response carrying our JSON-RPC `id`
     * so server-sent notifications don't hijack the result.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>|\WP_Error
     */
    private function parseJsonRpcResponse(array $response, int $expectedId): array|\WP_Error
    {
        $body = wp_remote_retrieve_body($response);
        $contentType = strtolower(self::scalarHeader($response, 'content-type'));

        if (str_starts_with($contentType, 'text/event-stream')) {
            $data = self::findSseResponse($body, $expectedId);
            if ($data === null) {
                return new \WP_Error('mcp_empty_stream', 'MCP SSE response contained no matching response event');
            }

            return $data;
        }

        if ($body === '') {
            return ['result' => []];
        }

        $decoded = json_decode($body, true);
        if (! is_array($decoded)) {
            return new \WP_Error('mcp_invalid_json', "MCP response was not valid JSON: {$body}");
        }

        return $decoded;
    }

    /**
     * Unwrap a WP HTTP response header that may be returned as a string or
     * an array when the server sends duplicate headers.
     *
     * @param  array<string, mixed>  $response
     */
    private static function scalarHeader(array $response, string $name): string
    {
        $value = wp_remote_retrieve_header($response, $name);
        if (is_array($value)) {
            $value = end($value);
        }

        return is_string($value) ? trim($value) : '';
    }

    /** @return array<string, mixed>|null */
    private static function findSseResponse(string $body, int $expectedId): ?array
    {
        /** @var list<string> $dataLines */
        $dataLines = [];
        /** @var array<string, mixed>|null $fallback */
        $fallback = null;

        /**
         * @param  list<string>  $lines
         * @return array<string, mixed>|null
         */
        $decodeEvent = static function (array $lines) use (&$fallback, $expectedId): ?array {
            if ($lines === []) {
                return null;
            }
            $decoded = json_decode(implode("\n", $lines), true);
            if (! is_array($decoded)) {
                return null;
            }
            if (array_key_exists('id', $decoded) && (string) $decoded['id'] === (string) $expectedId) {
                return $decoded;
            }
            if ($fallback === null && (isset($decoded['result']) || isset($decoded['error'])) && ! isset($decoded['method'])) {
                $fallback = $decoded;
            }

            return null;
        };

        foreach (preg_split("/\r?\n/", $body) ?: [] as $line) {
            if ($line === '') {
                $matched = $decodeEvent($dataLines);
                $dataLines = [];
                if ($matched !== null) {
                    return $matched;
                }

                continue;
            }
            if (str_starts_with($line, 'data:')) {
                $val = substr($line, 5);
                if (str_starts_with($val, ' ')) {
                    $val = substr($val, 1);
                }
                $dataLines[] = $val;
            }
        }

        $matched = $decodeEvent($dataLines);
        if ($matched !== null) {
            return $matched;
        }

        return $fallback;
    }

    /** @param array<int, mixed> $content */
    private static function extractText(array $content): ?string
    {
        $parts = [];
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && isset($block['text'])) {
                $parts[] = (string) $block['text'];
            }
        }

        return $parts ? implode("\n", $parts) : null;
    }
}
