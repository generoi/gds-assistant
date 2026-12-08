<?php

namespace GeneroWP\Assistant\Llm;

/**
 * Google Gemini provider. Uses the generateContent API with function calling.
 * Unique format (functionDeclarations, not OpenAI-style tools).
 */
class GeminiProvider implements LlmProviderInterface
{
    private const API_BASE = 'https://generativelanguage.googleapis.com/v1beta/models';

    public function __construct(
        protected readonly string $apiKey,
        protected readonly string $model = 'gemini-2.5-flash-preview-05-20',
        protected readonly int $maxTokens = 4096,
    ) {}

    public function name(): string
    {
        return 'gemini';
    }

    /**
     * The streaming endpoint URL. Subclasses can override for alternate backends (e.g. Vertex).
     */
    protected function apiUrl(): string
    {
        return self::API_BASE."/{$this->model}:streamGenerateContent?alt=sse";
    }

    public function stream(
        array $messages,
        array $tools,
        callable $onEvent,
        ?string $systemPrompt = null,
    ): array {
        $url = $this->apiUrl();

        $payload = [
            'contents' => self::convertMessages($messages),
            'generationConfig' => [
                'maxOutputTokens' => $this->maxTokens,
            ],
        ];

        if ($systemPrompt) {
            $payload['systemInstruction'] = [
                'parts' => [['text' => $systemPrompt]],
            ];
        }

        if (! empty($tools)) {
            $payload['tools'] = [
                ['functionDeclarations' => self::convertTools($tools)],
            ];

            // Google Search grounding is DISABLED by default because Gemini
            // rejects multi-tool payloads on most 2.5 variants with:
            //   "Multiple tools are supported only when they are all search tools."
            // Even though the 2026 docs claim function calling + google_search
            // can be combined, it only works on Gemini 3 / 2.5-pro reliably.
            // Cross-provider web access via gds/web-fetch works uniformly and
            // doesn't trigger this restriction, so prefer that. Sites running
            // exclusively on Gemini 3 Pro can re-enable via the filter.
            if (apply_filters('gds-assistant/gemini_web_tools', false)) {
                $payload['tools'][] = ['google_search' => new \stdClass];
            }
        }

        $contentBlocks = [];
        $currentIndex = -1;
        $lastUsage = null;
        $usageEmitted = false;

        $stream = SseStreamReader::stream(
            $url,
            [
                'Content-Type: application/json',
                'x-goog-api-key: '.$this->apiKey,
            ],
            (string) json_encode($payload),
            function (array $event) use (&$contentBlocks, &$currentIndex, &$lastUsage, &$usageEmitted, $onEvent) {
                $this->processChunk($event, $contentBlocks, $currentIndex, $onEvent, $lastUsage, $usageEmitted);
            },
        );

        // Emit final cumulative usage once after stream ends if not already emitted on finishReason.
        if (! $usageEmitted && is_array($lastUsage)) {
            $onEvent('usage', $lastUsage);
        }

        if ($stream['curlError'] !== '') {
            $onEvent('error', ['message' => 'curl error: '.$stream['curlError']]);
        }
        if ($stream['httpCode'] >= 400) {
            $onEvent('error', ['message' => SseStreamReader::describeHttpError($stream['httpCode'], $stream['errorBody'])]);
        }

        return $contentBlocks;
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<array<string, mixed>>  $contentBlocks
     * @param  callable(string, array<string, mixed>): void  $onEvent
     * @param  array<string, int>|null  $lastUsage
     */
    private function processChunk(
        array $event,
        array &$contentBlocks,
        int &$currentIndex,
        callable $onEvent,
        ?array &$lastUsage = null,
        bool &$usageEmitted = false,
    ): void {
        $parts = $event['candidates'][0]['content']['parts'] ?? [];

        foreach ($parts as $part) {
            if (isset($part['text'])) {
                if (! isset($contentBlocks[$currentIndex]) || ($contentBlocks[$currentIndex]['type'] ?? '') !== 'text') {
                    $currentIndex++;
                    $contentBlocks[$currentIndex] = ['type' => 'text', 'text' => ''];
                }
                $contentBlocks[$currentIndex]['text'] .= $part['text'];
                $onEvent('text_delta', ['text' => $part['text']]);
            }

            if (isset($part['functionCall'])) {
                $currentIndex++;
                $name = $part['functionCall']['name'];
                $args = $part['functionCall']['args'] ?? [];

                $block = [
                    'type' => 'tool_use',
                    'id' => 'gemini_'.uniqid(),
                    'name' => $name,
                    'input' => $args ?: new \stdClass,
                ];

                // Gemini 2.5+/3 thinking models attach a thoughtSignature to
                // functionCall parts. We must echo it back verbatim in the
                // conversation history or the API rejects with 400.
                if (isset($part['thoughtSignature'])) {
                    $block['_thought_signature'] = $part['thoughtSignature'];
                }

                $contentBlocks[$currentIndex] = $block;

                $onEvent('tool_use_start', [
                    'id' => $contentBlocks[$currentIndex]['id'],
                    'name' => $name,
                    'input' => $args ?: new \stdClass,
                ]);
            }
        }

        // Gemini sends cumulative usageMetadata on every chunk; only track the
        // latest snapshot and emit it once when the stream finishes (fixes
        // 10x-50x token overcounting across streaming chunks).
        $usage = $event['usageMetadata'] ?? null;
        if (is_array($usage)) {
            $lastUsage = [
                'input_tokens' => (int) ($usage['promptTokenCount'] ?? 0),
                'output_tokens' => (int) ($usage['candidatesTokenCount'] ?? 0),
                'cache_read_tokens' => (int) ($usage['cachedContentTokenCount'] ?? 0),
                'cache_write_tokens' => 0,
            ];
        }

        // Finish reason
        $finishReason = $event['candidates'][0]['finishReason'] ?? null;
        if ($finishReason !== null) {
            if (! $usageEmitted && is_array($lastUsage)) {
                $onEvent('usage', $lastUsage);
                $usageEmitted = true;
            }
            if ($finishReason === 'STOP' || $finishReason === 'MAX_TOKENS') {
                $onEvent('message_stop', ['stop_reason' => 'end_turn']);
            }
        }
    }

    /**
     * Convert messages to Gemini format.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function convertMessages(array $messages): array
    {
        $contents = [];
        // Map tool_use_id → function name so functionResponse.name gets the
        // real function name instead of the opaque tool_use_id.
        $toolNamesById = [];
        foreach ($messages as $m) {
            if (($m['role'] ?? '') !== 'assistant' || ! is_array($m['content'] ?? null)) {
                continue;
            }
            foreach ($m['content'] as $b) {
                if (is_array($b) && ($b['type'] ?? '') === 'tool_use' && ! empty($b['id']) && ! empty($b['name'])) {
                    $toolNamesById[(string) $b['id']] = (string) $b['name'];
                }
            }
        }

        foreach ($messages as $msg) {
            $role = $msg['role'] ?? 'user';
            $content = $msg['content'] ?? '';

            // Map roles
            $geminiRole = $role === 'assistant' ? 'model' : 'user';

            if (is_string($content)) {
                $contents[] = [
                    'role' => $geminiRole,
                    'parts' => [['text' => $content]],
                ];

                continue;
            }

            if (is_array($content)) {
                $parts = [];
                foreach ($content as $block) {
                    $type = $block['type'] ?? '';

                    if ($type === 'text') {
                        $parts[] = ['text' => $block['text'] ?? ''];
                    } elseif ($type === 'tool_use') {
                        $part = [
                            'functionCall' => [
                                'name' => $block['name'] ?? '',
                                'args' => $block['input'] ?? new \stdClass,
                            ],
                        ];
                        // Echo back thoughtSignature for Gemini thinking models
                        if (! empty($block['_thought_signature'])) {
                            $part['thoughtSignature'] = $block['_thought_signature'];
                        }
                        $parts[] = $part;
                    } elseif ($type === 'image') {
                        $source = $block['source'] ?? [];
                        if (($source['type'] ?? '') === 'url') {
                            // Download safely (SSRF-protected) and inline — Gemini can't fetch arbitrary URLs.
                            $fetched = SafeImageFetcher::fetch((string) ($source['url'] ?? ''));
                            if ($fetched !== null) {
                                $parts[] = [
                                    'inlineData' => [
                                        'mimeType' => $fetched['media_type'],
                                        'data' => $fetched['data'],
                                    ],
                                ];
                            }
                        } else {
                            $parts[] = [
                                'inlineData' => [
                                    'mimeType' => $source['media_type'] ?? 'image/png',
                                    'data' => $source['data'] ?? '',
                                ],
                            ];
                        }
                    } elseif ($type === 'tool_result') {
                        $raw = (string) ($block['content'] ?? '');
                        if ($raw === '') {
                            $decoded = [];
                        } else {
                            $decoded = json_decode($raw, true);
                            if ($decoded === null) {
                                // Invalid JSON — forward the raw text.
                                $decoded = ['result' => $raw];
                            } elseif (! is_array($decoded) || array_is_list($decoded)) {
                                $decoded = ['result' => $decoded];
                            }
                        }
                        $toolUseId = (string) ($block['tool_use_id'] ?? '');
                        $parts[] = [
                            'functionResponse' => [
                                'name' => $toolNamesById[$toolUseId] ?? $toolUseId,
                                'response' => $decoded,
                            ],
                        ];
                    }
                }

                if ($parts) {
                    $contents[] = ['role' => $geminiRole, 'parts' => $parts];
                }
            }
        }

        return $contents;
    }

    /**
     * Convert tools to Gemini's functionDeclarations format.
     *
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<int, array<string, mixed>>
     */
    private static function convertTools(array $tools): array
    {
        return array_map(fn ($tool) => [
            'name' => $tool['name'],
            'description' => $tool['description'] ?? '',
            'parameters' => self::sanitizeSchema($tool['input_schema'] ?? ['type' => 'object']),
        ], $tools);
    }

    /**
     * Gemini's schema is stricter — only supports a subset of JSON Schema.
     * Remove unsupported keys and ensure compatibility.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function sanitizeSchema(array $schema): array
    {
        // Remove keys Gemini doesn't support
        unset($schema['additionalProperties'], $schema['$schema'], $schema['title']);

        // Gemini requires enum values to be strings — convert integers and filter empties
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $schema['enum'] = array_values(array_filter(
                array_map(fn ($v) => is_int($v) || is_float($v) ? (string) $v : $v, $schema['enum']),
                fn ($v) => $v !== '' && $v !== null,
            ));
            if (empty($schema['enum'])) {
                unset($schema['enum']);
            }
            // If enum has strings but type is integer, change type to string
            if (($schema['type'] ?? '') === 'integer' && ! empty($schema['enum'])) {
                $schema['type'] = 'string';
            }
        }

        // Gemini doesn't support type arrays like ["string", "object"].
        // Flatten to the first type.
        if (isset($schema['type']) && is_array($schema['type'])) {
            $schema['type'] = $schema['type'][0];
        }

        // Gemini doesn't support oneOf/anyOf — flatten to first option
        foreach (['oneOf', 'anyOf'] as $key) {
            if (isset($schema[$key]) && is_array($schema[$key])) {
                $first = $schema[$key][0] ?? [];
                unset($schema[$key]);
                if (is_array($first)) {
                    $schema = array_merge($schema, $first);
                }
            }
        }

        // Recursively sanitize nested schemas
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as &$prop) {
                if (is_array($prop)) {
                    $prop = self::sanitizeSchema($prop);
                }
            }
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = self::sanitizeSchema($schema['items']);
        }

        return $schema;
    }
}
