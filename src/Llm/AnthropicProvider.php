<?php

namespace GeneroWP\Assistant\Llm;

class AnthropicProvider implements LlmProviderInterface
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';

    private const API_VERSION = '2023-06-01';

    /** Friendly name → model ID mapping */
    public const MODELS = [
        'haiku' => 'claude-haiku-4-5-20251001',
        'sonnet' => 'claude-sonnet-4-6',
        'opus' => 'claude-opus-4-6',
    ];

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model = 'claude-sonnet-4-6',
        private readonly int $maxTokens = 4096,
        private readonly bool $useAdvisor = false,
    ) {}

    public function name(): string
    {
        return 'anthropic';
    }

    public function stream(
        array $messages,
        array $tools,
        callable $onEvent,
        ?string $systemPrompt = null,
    ): array {
        $payload = [
            'model' => $this->model,
            'max_tokens' => $this->maxTokens,
            'stream' => true,
            'messages' => self::cacheControlLastMessage(self::convertUrlImages($messages)),
        ];

        if ($systemPrompt) {
            // Use cache_control on system prompt — it's stable across turns.
            // Currently using 5-minute TTL (default). Anthropic also supports
            // 1-hour TTL via cache_control: {type:'ephemeral', ttl:'1h'} at
            // 2x write cost (vs 1.25x for 5m) but 0.1x reads for a full hour.
            // Worth enabling if users commonly pause 5+ minutes between
            // messages — break-even is ~3 reads within the hour.
            $payload['system'] = [
                [
                    'type' => 'text',
                    'text' => $systemPrompt,
                    'cache_control' => ['type' => 'ephemeral'],
                ],
            ];
        }

        if (! empty($tools)) {
            $payload['tools'] = $tools;
            // Mark last tool with cache_control — tools are stable across turns
            $lastIdx = count($payload['tools']) - 1;
            $payload['tools'][$lastIdx]['cache_control'] = ['type' => 'ephemeral'];
        }

        // Advisor strategy: add advisor tool with Opus as the advisor model
        if ($this->useAdvisor) {
            $payload['tools'][] = [
                'type' => 'advisor_20260301',
                'name' => 'advisor',
                'model' => self::MODELS['opus'],
            ];
        }

        // Enable Anthropic's built-in web_search/web_fetch server tools.
        // Filter can disable if sites want to restrict to gds/web-fetch only.
        if (apply_filters('gds-assistant/anthropic_web_tools', true)) {
            $payload['tools'][] = [
                'type' => 'web_search_20250305',
                'name' => 'web_search',
                'max_uses' => 3,
            ];
            $payload['tools'][] = [
                'type' => 'web_fetch_20250910',
                'name' => 'web_fetch',
                'max_uses' => 5,
            ];
        }

        $contentBlocks = [];
        $currentIndex = -1;
        $inputJsonBuffer = '';
        $startUsage = [];

        $headers = [
            'Content-Type: application/json',
            'x-api-key: '.$this->apiKey,
            'anthropic-version: '.self::API_VERSION,
        ];
        if ($this->useAdvisor) {
            $headers[] = 'anthropic-beta: advisor-tool-2026-03-01';
        }

        $stream = SseStreamReader::stream(
            self::API_URL,
            $headers,
            (string) json_encode($payload),
            function (array $event) use (&$contentBlocks, &$currentIndex, &$inputJsonBuffer, &$startUsage, $onEvent) {
                // Anthropic events always carry `type`; anything else is
                // garbage we can't route.
                if (! isset($event['type'])) {
                    return;
                }
                $this->processEvent(
                    $event,
                    $contentBlocks,
                    $currentIndex,
                    $inputJsonBuffer,
                    $onEvent,
                    $startUsage,
                );
            },
        );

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
     * @param  array<string, int>  $startUsage
     */
    private function processEvent(
        array $event,
        array &$contentBlocks,
        int &$currentIndex,
        string &$inputJsonBuffer,
        callable $onEvent,
        array &$startUsage = [],
    ): void {
        switch ($event['type']) {
            case 'message_start':
                $usage = $event['message']['usage'] ?? null;
                if (is_array($usage)) {
                    $startUsage = [
                        'input_tokens' => (int) ($usage['input_tokens'] ?? 0),
                        'cache_read_input_tokens' => (int) ($usage['cache_read_input_tokens'] ?? 0),
                        'cache_creation_input_tokens' => (int) ($usage['cache_creation_input_tokens'] ?? 0),
                    ];
                }
                break;

            case 'content_block_start':
                $currentIndex = $event['index'];
                $block = $event['content_block'];

                if ($block['type'] === 'text') {
                    $contentBlocks[$currentIndex] = ['type' => 'text', 'text' => ''];
                } elseif ($block['type'] === 'tool_use') {
                    $inputJsonBuffer = '';
                    $contentBlocks[$currentIndex] = [
                        'type' => 'tool_use',
                        'id' => $block['id'],
                        'name' => $block['name'],
                        'input' => new \stdClass,
                    ];

                    $onEvent('tool_use_start', [
                        'id' => $block['id'],
                        'name' => $block['name'],
                        'input' => new \stdClass,
                    ]);
                } elseif ($block['type'] === 'server_tool_use') {
                    // Advisor tool call — store in content blocks for round-tripping
                    $contentBlocks[$currentIndex] = [
                        'type' => 'server_tool_use',
                        'id' => $block['id'],
                        'name' => $block['name'],
                        'input' => new \stdClass,
                    ];
                    $onEvent('text_delta', ['text' => "\n_Consulting advisor..._\n"]);
                } elseif ($block['type'] === 'advisor_tool_result') {
                    // Advisor result — store verbatim for round-tripping
                    $contentBlocks[$currentIndex] = [
                        'type' => 'advisor_tool_result',
                        'tool_use_id' => $block['tool_use_id'],
                        'content' => $block['content'],
                    ];
                }
                break;

            case 'content_block_delta':
                $delta = $event['delta'];

                if ($delta['type'] === 'text_delta' && isset($contentBlocks[$currentIndex])) {
                    $contentBlocks[$currentIndex]['text'] .= $delta['text'];
                    $onEvent('text_delta', ['text' => $delta['text']]);
                } elseif ($delta['type'] === 'input_json_delta') {
                    $inputJsonBuffer .= $delta['partial_json'];
                }
                break;

            case 'content_block_stop':
                if (isset($contentBlocks[$currentIndex]) && ($contentBlocks[$currentIndex]['type'] ?? '') === 'tool_use') {
                    if ($inputJsonBuffer === '') {
                        $contentBlocks[$currentIndex]['input'] = new \stdClass;
                    } else {
                        $parsed = json_decode($inputJsonBuffer, true);
                        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($parsed)) {
                            $contentBlocks[$currentIndex]['input'] = new \stdClass;
                            $contentBlocks[$currentIndex]['_malformed_json'] = 'Tool call JSON was malformed or truncated.';
                        } else {
                            // Must be an object (not empty array) for the Anthropic API — {} not []
                            $contentBlocks[$currentIndex]['input'] = $parsed ?: new \stdClass;
                        }
                    }
                }
                $inputJsonBuffer = '';
                break;

            case 'message_stop':
                $onEvent('message_stop', [
                    'stop_reason' => 'end_turn',
                ]);
                break;

            case 'message_delta':
                if (isset($event['usage'])) {
                    // Anthropic sends input_tokens / cache_* in message_start
                    // and typically only output_tokens in message_delta; merge
                    // both so input and cache tokens are never lost.
                    $uncached = (int) ($event['usage']['input_tokens'] ?? $startUsage['input_tokens'] ?? 0);
                    $cacheRead = (int) ($event['usage']['cache_read_input_tokens'] ?? $startUsage['cache_read_input_tokens'] ?? 0);
                    $cacheWrite = (int) ($event['usage']['cache_creation_input_tokens'] ?? $startUsage['cache_creation_input_tokens'] ?? 0);
                    $onEvent('usage', [
                        // Normalize: input_tokens = total (uncached + cached),
                        // matching OpenAI/Gemini convention so the frontend has
                        // one consistent formula across all providers.
                        'input_tokens' => $uncached + $cacheRead + $cacheWrite,
                        'output_tokens' => (int) ($event['usage']['output_tokens'] ?? 0),
                        'cache_read_tokens' => $cacheRead,
                        'cache_write_tokens' => $cacheWrite,
                    ]);
                }
                break;

            case 'error':
                $onEvent('error', [
                    'message' => $event['error']['message'] ?? 'Unknown API error',
                ]);
                break;
        }
    }

    /**
     * Convert URL-based image blocks to base64 for the Anthropic API.
     * Anthropic can't fetch arbitrary URLs (especially local/private ones).
     */
    /**
     * Mark the last content block of the last message with cache_control so
     * Anthropic caches the full conversation history up to that point. Every
     * subsequent request in the same session pays ~10% input cost for the
     * cached portion instead of full price.
     *
     * Skipped on very short conversations (<3 messages) where caching the
     * first-message prefix isn't worth the 5-minute TTL overhead.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function cacheControlLastMessage(array $messages): array
    {
        if (count($messages) < 3) {
            return $messages;
        }

        // Find the last message with array content and add cache_control to
        // its last block. If content is a string, wrap it into a text block
        // first so cache_control has somewhere to live.
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            $content = $messages[$i]['content'] ?? null;

            if (is_string($content)) {
                $messages[$i]['content'] = [[
                    'type' => 'text',
                    'text' => $content,
                    'cache_control' => ['type' => 'ephemeral'],
                ]];

                return $messages;
            }

            if (is_array($content) && $content) {
                $lastBlock = &$messages[$i]['content'][count($content) - 1];
                if (is_array($lastBlock)) {
                    $lastBlock['cache_control'] = ['type' => 'ephemeral'];
                }

                return $messages;
            }
        }

        return $messages;
    }

    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function convertUrlImages(array $messages): array
    {
        return array_map(function (array $msg) {
            if (! is_array($msg['content'] ?? null)) {
                return $msg;
            }

            $converted = [];
            foreach ($msg['content'] as $block) {
                if (is_array($block)) {
                    // Strip provider-specific metadata that Anthropic rejects.
                    unset($block['_thought_signature'], $block['_malformed_json']);
                }

                if (! is_array($block) || ($block['type'] ?? '') !== 'image') {
                    $converted[] = $block;

                    continue;
                }

                $source = $block['source'] ?? [];
                if (($source['type'] ?? '') !== 'url') {
                    $converted[] = $block;

                    continue;
                }

                $url = (string) ($source['url'] ?? '');
                $fetched = SafeImageFetcher::fetch($url);
                if ($fetched === null) {
                    continue;
                }

                $converted[] = [
                    'type' => 'image',
                    'source' => [
                        'type' => 'base64',
                        'media_type' => $fetched['media_type'],
                        'data' => $fetched['data'],
                    ],
                ];
            }

            $msg['content'] = $converted;

            return $msg;
        }, $messages);
    }
}
