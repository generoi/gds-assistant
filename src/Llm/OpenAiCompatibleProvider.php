<?php

namespace GeneroWP\Assistant\Llm;

/**
 * OpenAI-compatible provider. Works with OpenAI, Mistral, Groq, xAI, DeepSeek.
 * All use the same API format — just different base URLs and API keys.
 */
class OpenAiCompatibleProvider implements LlmProviderInterface
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly int $maxTokens = 4096,
        private readonly string $baseUrl = 'https://api.openai.com/v1',
        private readonly string $providerName = 'openai',
    ) {}

    public function name(): string
    {
        return $this->providerName;
    }

    public function stream(
        array $messages,
        array $tools,
        callable $onEvent,
        ?string $systemPrompt = null,
    ): array {
        // Convert messages to OpenAI format
        $oaiMessages = [];

        if ($systemPrompt) {
            $oaiMessages[] = ['role' => 'system', 'content' => $systemPrompt];
        }

        foreach ($messages as $msg) {
            foreach (self::convertMessageToList($msg) as $converted) {
                $oaiMessages[] = $converted;
            }
        }

        // OpenAI's reasoning models (o1/o3/o4/gpt-5) require
        // `max_completion_tokens` and reject the legacy `max_tokens`. Other
        // OpenAI-compatible providers (Mistral, Groq, xAI, DeepSeek) still use
        // `max_tokens`, so we only swap the field when talking to OpenAI.
        $isOpenAi = $this->providerName === 'openai';
        $isReasoningModel = $isOpenAi && preg_match('/^(o1|o3|o4|gpt-5)/', $this->model);
        $tokenField = $isReasoningModel ? 'max_completion_tokens' : 'max_tokens';

        $payload = [
            'model' => $this->model,
            $tokenField => $this->maxTokens,
            'stream' => true,
            'messages' => $oaiMessages,
        ];

        if (! empty($tools)) {
            $payload['tools'] = self::convertTools($tools);
        }

        // Request usage stats in streaming mode (OpenAI-specific, ignored by others)
        $payload['stream_options'] = ['include_usage' => true];

        // Prompt caching: improve cache hit rate via a routing hint and extend
        // TTL from the default 5-10min to 24h. Only applies to OpenAI proper
        // (ignored by Mistral/Groq/xAI). Cached input tokens are 50-90%
        // cheaper depending on model. Zero-config — happens automatically on
        // the OpenAI side; these params just improve hit rates.
        if (str_contains($this->baseUrl, 'openai.com')) {
            $payload['prompt_cache_key'] = 'gds-assistant';
            $payload['prompt_cache_retention'] = '24h';
        }

        $contentBlocks = [];
        $currentIndex = -1;
        $toolCallBuffers = []; // id => {name, arguments_json}

        $stream = SseStreamReader::stream(
            $this->baseUrl.'/chat/completions',
            [
                'Content-Type: application/json',
                'Authorization: Bearer '.$this->apiKey,
            ],
            (string) json_encode($payload),
            function (array $event) use (&$contentBlocks, &$currentIndex, &$toolCallBuffers, $onEvent) {
                $this->processChunk(
                    $event,
                    $contentBlocks,
                    $currentIndex,
                    $toolCallBuffers,
                    $onEvent,
                );
            },
            // OpenAI uses `data: [DONE]` (or `data:[DONE]`) as the stream
            // terminator — skip it before the default JSON parse.
            fn (string $line) => $line === 'data: [DONE]' || $line === 'data:[DONE]',
        );
        $httpCode = $stream['httpCode'];
        $curlError = $stream['curlError'];
        $errorBody = $stream['errorBody'];

        // Flush any remaining tool call arguments that weren't finalized
        if (! empty($toolCallBuffers)) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                error_log('[gds-assistant] OpenAI: flushing '.count($toolCallBuffers).' unflushed tool call buffers');
            }
            foreach ($toolCallBuffers as $tcIdx => $tc) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    error_log("[gds-assistant] OpenAI: buffer[$tcIdx] id={$tc['id']} name={$tc['name']} args_len=".strlen($tc['arguments']));
                }
                foreach ($contentBlocks as &$block) {
                    if (($block['type'] ?? '') === 'tool_use' && ($block['id'] ?? '') === $tc['id']) {
                        self::applyToolArguments($block, $tc['arguments']);
                        break;
                    }
                }
            }
        }

        // Debug: log final contentBlocks metadata (never raw args) only under WP_DEBUG
        if (defined('WP_DEBUG') && WP_DEBUG) {
            foreach ($contentBlocks as $i => $block) {
                if (($block['type'] ?? '') === 'tool_use') {
                    $inputJson = (string) json_encode($block['input'] ?? null);
                    error_log("[gds-assistant] OpenAI: final block[$i] tool_use name={$block['name']} input_len=".strlen($inputJson));
                }
            }
        }

        if ($curlError) {
            $onEvent('error', ['message' => 'curl error: '.$curlError]);
        }

        if ($httpCode >= 400) {
            $onEvent('error', ['message' => SseStreamReader::describeHttpError($httpCode, $errorBody)]);
        }

        return $contentBlocks;
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<array<string, mixed>>  $contentBlocks
     * @param  array<int|string, array<string, mixed>>  $toolCallBuffers
     * @param  callable(string, array<string, mixed>): void  $onEvent
     */
    private function processChunk(
        array $event,
        array &$contentBlocks,
        int &$currentIndex,
        array &$toolCallBuffers,
        callable $onEvent,
    ): void {
        $delta = $event['choices'][0]['delta'] ?? null;
        $finishReason = $event['choices'][0]['finish_reason'] ?? null;
        $usage = $event['usage'] ?? null;

        if ($delta && is_array($delta)) {
            // Text content
            if (isset($delta['content']) && $delta['content'] !== '') {
                if (! isset($contentBlocks[$currentIndex]) || ($contentBlocks[$currentIndex]['type'] ?? '') !== 'text') {
                    $currentIndex++;
                    $contentBlocks[$currentIndex] = ['type' => 'text', 'text' => ''];
                }
                $contentBlocks[$currentIndex]['text'] .= $delta['content'];
                $onEvent('text_delta', ['text' => $delta['content']]);
            }

            // Tool calls (streamed incrementally)
            if (! empty($delta['tool_calls'])) {
                foreach ($delta['tool_calls'] as $tc) {
                    $tcIndex = $tc['index'] ?? 0;

                    if (isset($tc['id'])) {
                        // New tool call starting
                        $toolCallBuffers[$tcIndex] = [
                            'id' => $tc['id'],
                            'name' => $tc['function']['name'] ?? '',
                            'arguments' => '',
                        ];

                        $currentIndex++;
                        $contentBlocks[$currentIndex] = [
                            'type' => 'tool_use',
                            'id' => $tc['id'],
                            'name' => $tc['function']['name'] ?? '',
                            'input' => new \stdClass,
                        ];

                        $onEvent('tool_use_start', [
                            'id' => $tc['id'],
                            'name' => $tc['function']['name'] ?? '',
                            'input' => new \stdClass,
                        ]);
                    }

                    if (isset($tc['function']['arguments'])) {
                        $toolCallBuffers[$tcIndex]['arguments'] .= $tc['function']['arguments'];
                    }
                }
            }
        }

        // Finish: parse tool call arguments.
        if ($finishReason && defined('WP_DEBUG') && WP_DEBUG) {
            $bufferSummary = [];
            foreach ($toolCallBuffers as $idx => $buf) {
                $bufferSummary[] = "[$idx] id={$buf['id']} name={$buf['name']} args_len=".strlen($buf['arguments']);
            }
            error_log("[gds-assistant] OpenAI: finish_reason={$finishReason} buffers=".count($toolCallBuffers).' '.implode('; ', $bufferSummary));
        }
        if ($finishReason === 'tool_calls' || ($finishReason === 'stop' && ! empty($toolCallBuffers))) {
            foreach ($toolCallBuffers as $tcIndex => $tc) {
                // Find the matching content block and update input
                foreach ($contentBlocks as &$block) {
                    if (($block['type'] ?? '') === 'tool_use' && ($block['id'] ?? '') === $tc['id']) {
                        self::applyToolArguments($block, $tc['arguments']);
                        break;
                    }
                }
            }
            $toolCallBuffers = [];
        }

        if ($finishReason === 'stop' || $finishReason === 'length') {
            $onEvent('message_stop', ['stop_reason' => $finishReason === 'length' ? 'max_tokens' : 'end_turn']);
        }

        if ($usage) {
            $cachedTokens = $usage['prompt_tokens_details']['cached_tokens'] ?? 0;
            $onEvent('usage', [
                'input_tokens' => $usage['prompt_tokens'] ?? 0,
                'output_tokens' => $usage['completion_tokens'] ?? 0,
                'cache_read_tokens' => $cachedTokens,
                'cache_write_tokens' => 0,
            ]);
        }
    }

    /**
     * Convert Anthropic-style tools to OpenAI format.
     *
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<int, array<string, mixed>>
     */
    private static function convertTools(array $tools): array
    {
        return array_map(fn ($tool) => [
            'type' => 'function',
            'function' => [
                'name' => $tool['name'],
                'description' => $tool['description'] ?? '',
                'parameters' => self::sanitizeSchema($tool['input_schema'] ?? ['type' => 'object']),
            ],
        ], $tools);
    }

    /**
     * Sanitize schema for OpenAI compatibility.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function sanitizeSchema(array $schema): array
    {
        // Flatten type arrays — OpenAI doesn't support ["string", "object"]
        if (isset($schema['type']) && is_array($schema['type'])) {
            $schema['type'] = $schema['type'][0];
        }

        // Array type must have items
        if (($schema['type'] ?? '') === 'array' && ! isset($schema['items'])) {
            $schema['items'] = ['type' => 'string'];
        }

        // Object type must have `properties` — OpenAI's strict validator (GPT-5+)
        // rejects object schemas without it with "object schema missing
        // properties". Some abilities declare `type: object` with no fields
        // (e.g. gds/help takes no inputs); give them an empty dict.
        if (($schema['type'] ?? '') === 'object' && ! isset($schema['properties'])) {
            $schema['properties'] = new \stdClass;
        }

        // Recursively sanitize properties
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

    /**
     * Parse accumulated JSON arguments for a tool call, flagging malformed/truncated
     * JSON so MessageLoop returns an error instead of executing with empty `{}`.
     *
     * @param  array<string, mixed>  $block
     */
    private static function applyToolArguments(array &$block, string $rawArgs): void
    {
        if ($rawArgs === '') {
            $block['input'] = new \stdClass;

            return;
        }

        $parsed = json_decode($rawArgs, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($parsed)) {
            $block['input'] = new \stdClass;
            $block['_malformed_json'] = 'Tool call JSON was malformed or truncated.';

            return;
        }

        $block['input'] = $parsed ?: new \stdClass;
    }

    /**
     * Convert a message into one or more OpenAI messages.
     * Emits one `role: 'tool'` message per `tool_result` block so parallel
     * tool calls work cleanly on OpenAI/Mistral/Groq/xAI/DeepSeek.
     *
     * @param  array<string, mixed>  $msg
     * @return list<array<string, mixed>>
     */
    private static function convertMessageToList(array $msg): array
    {
        $content = $msg['content'] ?? '';
        if (is_array($content)) {
            $toolMessages = [];
            foreach ($content as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'tool_result') {
                    $toolMessages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $block['tool_use_id'] ?? '',
                        'content' => is_string($block['content'] ?? null)
                            ? $block['content']
                            : (string) json_encode($block['content'] ?? ''),
                    ];
                }
            }
            if ($toolMessages !== []) {
                return $toolMessages;
            }
        }

        return [self::convertMessage($msg)];
    }

    /**
     * Convert a message to OpenAI format.
     * Handles Anthropic-style content blocks and tool results.
     *
     * @param  array<string, mixed>  $msg
     * @return array<string, mixed>
     */
    private static function convertMessage(array $msg): array
    {
        $role = $msg['role'] ?? 'user';
        $content = $msg['content'] ?? '';

        // Simple string content
        if (is_string($content)) {
            return ['role' => $role, 'content' => $content];
        }

        // Array of content blocks (Anthropic format)
        if (is_array($content)) {
            // Check for tool_result blocks (user role with tool results)
            $hasToolResults = false;
            foreach ($content as $block) {
                if (($block['type'] ?? '') === 'tool_result') {
                    $hasToolResults = true;
                    break;
                }
            }

            if ($hasToolResults) {
                // Convert to OpenAI's tool message format (one message per result)
                // Return the first one — MessageLoop sends them individually
                foreach ($content as $block) {
                    if (($block['type'] ?? '') === 'tool_result') {
                        return [
                            'role' => 'tool',
                            'tool_call_id' => $block['tool_use_id'] ?? '',
                            'content' => is_string($block['content'] ?? null)
                                ? $block['content']
                                : json_encode($block['content'] ?? ''),
                        ];
                    }
                }
            }

            // Check for tool_use blocks (assistant role)
            $toolCalls = [];
            $textParts = [];
            foreach ($content as $block) {
                if (($block['type'] ?? '') === 'tool_use') {
                    $toolCalls[] = [
                        'id' => $block['id'] ?? '',
                        'type' => 'function',
                        'function' => [
                            'name' => $block['name'] ?? '',
                            'arguments' => json_encode($block['input'] ?? new \stdClass),
                        ],
                    ];
                } elseif (($block['type'] ?? '') === 'text') {
                    $textParts[] = $block['text'] ?? '';
                }
            }

            if ($toolCalls) {
                $msg = [
                    'role' => 'assistant',
                    'content' => implode('', $textParts) ?: null,
                    'tool_calls' => $toolCalls,
                ];

                return array_filter($msg, fn ($v) => $v !== null);
            }

            // Check for image blocks (vision content)
            $hasImages = false;
            foreach ($content as $block) {
                if (($block['type'] ?? '') === 'image') {
                    $hasImages = true;
                    break;
                }
            }

            if ($hasImages) {
                $parts = [];
                foreach ($content as $block) {
                    if (($block['type'] ?? '') === 'text') {
                        $parts[] = ['type' => 'text', 'text' => $block['text'] ?? ''];
                    } elseif (($block['type'] ?? '') === 'image') {
                        $source = $block['source'] ?? [];
                        if (($source['type'] ?? '') === 'url') {
                            $url = $source['url'];
                        } else {
                            $mediaType = $source['media_type'] ?? 'image/png';
                            $data = $source['data'] ?? '';
                            $url = "data:{$mediaType};base64,{$data}";
                        }
                        $parts[] = [
                            'type' => 'image_url',
                            'image_url' => ['url' => $url],
                        ];
                    }
                }

                return ['role' => $role, 'content' => $parts];
            }

            // Plain text blocks
            $text = implode('', array_map(fn ($b) => $b['text'] ?? '', $content));

            return ['role' => $role, 'content' => $text];
        }

        return ['role' => $role, 'content' => (string) $content];
    }
}
