<?php

namespace GeneroWP\Assistant\Llm;

use GeneroWP\Assistant\Api\TokenBudget;
use GeneroWP\Assistant\Bridge\AbilitiesToolProvider;
use GeneroWP\Assistant\Bridge\EditorToolProvider;
use GeneroWP\Assistant\Bridge\ToolRegistry;
use GeneroWP\Assistant\Bridge\ToolRestrictor;
use GeneroWP\Assistant\Storage\AuditLog;
use Illuminate\Support\Facades\Log;

class MessageLoop
{
    private int $inputTokens = 0;

    private int $cacheCreationTokens = 0;

    private int $cacheReadTokens = 0;

    private int $outputTokens = 0;

    public function getCacheCreationTokens(): int
    {
        return $this->cacheCreationTokens;
    }

    public function getCacheReadTokens(): int
    {
        return $this->cacheReadTokens;
    }

    private string $updatedSummary = '';

    public function __construct(
        private readonly LlmProviderInterface $provider,
        private readonly ToolRegistry $toolRegistry,
        private readonly ?AuditLog $auditLog = null,
        private readonly string $conversationUuid = '',
        private readonly int $userId = 0,
        private readonly string $existingSummary = '',
    ) {}

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function getUpdatedSummary(): string
    {
        return $this->updatedSummary;
    }

    /**
     * Run the agentic loop: stream LLM response, execute tool calls, repeat.
     *
     * @param  array<int, array<string, mixed>>  $messages  Conversation messages
     * @param  callable(string, array<string, mixed>): void  $onEvent  SSE event callback
     * @param  string|null  $systemPrompt  System prompt
     * @return array<int, array<string, mixed>> Updated messages array (including assistant + tool results)
     */
    public function run(
        array $messages,
        callable $onEvent,
        ?string $systemPrompt = null,
    ): array {
        $maxIterations = apply_filters('gds-assistant/max_iterations', 25);
        $tools = $this->toolRegistry->getAllTools();
        $tools = apply_filters('gds-assistant/tools', $tools);

        // Build execution-time allowlist from the filtered tools (including
        // underscore-for-hyphen aliases) so models can never invoke tools
        // filtered out by ToolRestrictor or bypass risk/approval checks via aliasing.
        $allowedTools = [];
        foreach ($tools as $t) {
            $tName = (string) ($t['name'] ?? '');
            if ($tName === '') {
                continue;
            }
            $allowedTools[$tName] = $t;
            $alias = str_replace('-', '_', $tName);
            if (! isset($allowedTools[$alias])) {
                $allowedTools[$alias] = $t;
            }
        }

        // Track token usage across iterations. All providers now emit
        // unified field names: cache_read_tokens / cache_write_tokens.
        // Explicit (int) casts: a provider that ever emits a string ("1024")
        // instead of an int would silently accumulate to 0 with the bare
        // `+= ($data[...] ?? 0)`, breaking budget tracking. Cast at the
        // boundary so accounting matches the type the rest of the loop
        // expects.
        $wrappedOnEvent = function (string $type, array $data) use ($onEvent) {
            if ($type === 'usage') {
                $this->inputTokens += (int) ($data['input_tokens'] ?? 0);
                $this->outputTokens += (int) ($data['output_tokens'] ?? 0);
                $this->cacheCreationTokens += (int) ($data['cache_write_tokens'] ?? 0);
                $this->cacheReadTokens += (int) ($data['cache_read_tokens'] ?? 0);
            }
            $onEvent($type, $data);
        };

        $cachedSummary = null;
        $cachedCutoff = 0;
        $hitIterationCap = false;

        for ($i = 0; $i < $maxIterations; $i++) {
            // Mid-loop daily token budget enforcement so a single long loop
            // cannot blow past the user's cap.
            if ($i > 0 && $this->userId > 0) {
                $budget = TokenBudget::budget();
                if ($budget > 0 && (TokenBudget::usedToday($this->userId) + $this->inputTokens + $this->outputTokens) >= $budget) {
                    $onEvent('error', ['message' => 'Daily AI token budget reached during this turn.']);
                    $onEvent('message_stop', ['stop_reason' => 'end_turn']);
                    break;
                }
            }

            // Compress context if conversation is getting long, reusing any
            // Level-3 summary computed earlier in this loop.
            $compressed = ContextCompressor::compress(
                $messages,
                $this->existingSummary,
                $cachedSummary,
                $cachedCutoff,
            );
            // Providers only accept {role, content}; drop display metadata we
            // carry on stored messages (e.g. per-message `ts` timestamps).
            $messagesForLlm = self::stripMessageMeta($compressed->messages);
            if ($compressed->summary !== '') {
                $this->updatedSummary = $compressed->summary;
            }
            if ($compressed->summarizedCutoff > 0) {
                $cachedSummary = $compressed->summary;
                $cachedCutoff = $compressed->summarizedCutoff;
            }
            // Log compression for debugging but don't show to user — once
            // a conversation is long enough, compression fires every turn
            // and the notices clutter the chat.
            if ($compressed->tokensBefore !== $compressed->tokensAfter) {
                error_log("[gds-assistant] Context compressed: {$compressed->tokensBefore} → {$compressed->tokensAfter} tokens");
            }

            $contentBlocks = $this->provider->stream(
                $messagesForLlm,
                $tools,
                $wrappedOnEvent,
                $systemPrompt,
            );

            // Add assistant message to conversation
            $assistantMessage = [
                'role' => 'assistant',
                'content' => array_values($contentBlocks),
            ];
            $messages[] = $assistantMessage;

            // Check for tool use blocks
            $toolUseBlocks = array_filter(
                $contentBlocks,
                fn ($block) => $block['type'] === 'tool_use',
            );

            if (empty($toolUseBlocks)) {
                break;
            }

            // Execute each tool and collect results.
            //
            // IMPORTANT: we must emit a tool_result for EVERY tool_use in the
            // assistant message, otherwise Anthropic (and other providers)
            // reject the next API call with "tool_use ids were found without
            // tool_result blocks". So when a dangerous tool needs approval we
            // still iterate the rest — if they're also dangerous they get
            // their own pending-approval stubs, if they're safe they execute
            // normally. The outer loop breaks at the end only when at least
            // one approval was requested.
            $toolResults = [];
            $pendingApproval = false;
            $pendingClient = false;

            foreach ($toolUseBlocks as $toolUse) {
                $rawName = (string) ($toolUse['name'] ?? '');

                // Reject malformed/truncated tool JSON instead of executing `{}`.
                if (! empty($toolUse['_malformed_json'])) {
                    $errPayload = ['error' => (string) $toolUse['_malformed_json']];
                    $onEvent('tool_result', [
                        'tool_use_id' => $toolUse['id'],
                        'result' => $errPayload,
                        'is_error' => true,
                    ]);
                    $toolResults[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $toolUse['id'],
                        'content' => (string) json_encode($errPayload),
                        'is_error' => true,
                    ];

                    continue;
                }

                $toolInput = json_decode((string) json_encode($toolUse['input'] ?? []), true) ?: [];

                // Resolve against the filtered execution-time allowlist BEFORE
                // risk/approval checks and execution.
                $toolDef = $allowedTools[$rawName]
                    ?? $allowedTools[str_replace('-', '_', $rawName)]
                    ?? null;

                // Client-executed editor tools run in the browser (never server-side).
                // Allow when present in the allowlist, or when no tools were registered
                // (unit tests invoking MessageLoop with an empty ToolRegistry).
                if (EditorToolProvider::isClientTool($rawName) && ($toolDef !== null || empty($tools))) {
                    $canonicalClientName = $toolDef !== null ? (string) $toolDef['name'] : $rawName;
                    $onEvent('client_tool_call', [
                        'tool_use_id' => $toolUse['id'],
                        'tool_name' => $canonicalClientName,
                        'input' => $toolInput,
                    ]);
                    $toolResults[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $toolUse['id'],
                        'content' => (string) json_encode(['status' => 'pending_client', 'tool_name' => $canonicalClientName]),
                        'is_error' => false,
                    ];
                    $pendingClient = true;

                    continue;
                }

                if ($toolDef === null) {
                    $errPayload = ['error' => "Tool '{$rawName}' is not available for the current model or session."];
                    $onEvent('tool_result', [
                        'tool_use_id' => $toolUse['id'],
                        'result' => $errPayload,
                        'is_error' => true,
                    ]);
                    $toolResults[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $toolUse['id'],
                        'content' => (string) json_encode($errPayload),
                        'is_error' => true,
                    ];

                    continue;
                }

                $canonicalName = (string) $toolDef['name'];
                $abilityName = AbilitiesToolProvider::toAbilityName($canonicalName);
                $isDestructive = $this->isDestructive($abilityName);
                $riskLevel = ToolRestrictor::classifyRisk($toolDef);

                $needsApproval = $riskLevel === 'dangerous' || ($riskLevel === 'moderate' && $isDestructive);

                // Per-invocation override: abilities can declare themselves
                // destructive statically but exempt specific inputs dynamically
                // (e.g. web-fetch auto-approves trusted hosts).
                $needsApproval = apply_filters(
                    'gds-assistant/tool_requires_approval',
                    $needsApproval,
                    $abilityName,
                    $toolInput,
                );

                if ($needsApproval) {
                    // If tool input contains a URL, surface its host so the
                    // UI can offer an "Approve & trust domain" option.
                    $trustableHost = null;
                    if (! empty($toolInput['url'])) {
                        $trustableHost = wp_parse_url((string) $toolInput['url'], PHP_URL_HOST) ?: null;
                    }

                    $onEvent('tool_approval_required', [
                        'tool_use_id' => $toolUse['id'],
                        'tool_name' => $abilityName,
                        'input' => $toolInput,
                        'trustable_host' => $trustableHost,
                    ]);

                    $toolResults[] = [
                        'type' => 'tool_result',
                        'tool_use_id' => $toolUse['id'],
                        'content' => (string) json_encode([
                            'status' => 'pending_approval',
                            'tool_name' => $abilityName,
                            'canonical_name' => $canonicalName,
                        ]),
                        'is_error' => false,
                    ];
                    $pendingApproval = true;

                    continue; // Keep iterating so every tool_use gets a paired tool_result
                }

                // Log the actual parsed input
                if (class_exists(Log::class)) {
                    try {
                        Log::info("[gds-assistant] Tool execute: {$abilityName}", [
                            'conversation' => $this->conversationUuid,
                            'input' => $toolInput,
                        ]);
                    } catch (\Throwable) {
                    }
                }

                $result = $this->toolRegistry->executeTool(
                    $canonicalName,
                    $toolInput,
                );

                $isError = is_wp_error($result);

                // Peel off the `_undo` snapshot an ability may attach: it's
                // stored on the audit row for later restore, but must NOT reach
                // the LLM, the SSE stream, or the saved conversation (it can be
                // large and is internal-only).
                $undoState = null;
                if (! $isError && is_array($result) && isset($result['_undo'])) {
                    $undoState = $result['_undo'];
                    unset($result['_undo']);
                }

                $resultContent = $isError
                    ? ['error' => $result->get_error_message()]
                    : $result;

                // Audit log
                $logged = ['id' => 0, 'undoable' => false];
                if ($this->auditLog) {
                    $logged = $this->auditLog->log(
                        $this->conversationUuid,
                        $this->userId,
                        $abilityName,
                        $toolInput,
                        $result,
                        $isError,
                        $isDestructive,
                        $undoState,
                    );
                }

                $resultEvent = [
                    'tool_use_id' => $toolUse['id'],
                    'result' => $resultContent,
                    'is_error' => $isError,
                ];
                // Tell the UI this action can be undone (drives the Undo button).
                if ($logged['undoable'] && $logged['id']) {
                    $resultEvent['undoable'] = true;
                    $resultEvent['audit_id'] = $logged['id'];
                    $resultEvent['undo_label'] = $undoState['label'] ?? 'Undo this action';
                }
                $onEvent('tool_result', $resultEvent);

                // Keep the full result — ContextCompressor handles
                // oversized tool results with structure-aware summarization
                // (see ContextCompressor::summarizeToolResult). The previous
                // blunt substring truncation at 20k chars produced INVALID
                // JSON, which made Gemini's functionResponse decode fail
                // and the LLM report "error retrieving the list".
                $encodedResult = json_encode($resultContent, JSON_INVALID_UTF8_SUBSTITUTE);
                $toolResults[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $toolUse['id'],
                    'content' => $encodedResult !== false ? $encodedResult : '{"error":"Failed to serialize tool result"}',
                    'is_error' => $isError,
                ];
            }

            // Add tool results as a user message
            $messages[] = ['role' => 'user', 'content' => $toolResults];

            // Break to hand control back: either the user must approve a
            // dangerous tool, or the browser must execute a client tool and
            // POST its result. Both resume on the next request.
            if ($pendingApproval || $pendingClient) {
                break;
            }

            if ($i === $maxIterations - 1) {
                $hitIterationCap = true;
            }
        }

        if ($hitIterationCap) {
            $onEvent('text_delta', [
                'text' => "\n\n_Reached the maximum number of tool iterations ({$maxIterations}) for this turn. Send a follow-up message to continue._",
            ]);
            $onEvent('message_stop', ['stop_reason' => 'end_turn']);
        }

        return $messages;
    }

    /**
     * Reduce messages to the {role, content} pair the providers accept, dropping
     * any display/storage metadata (e.g. per-message `ts`). Applied only to the
     * provider-bound copy — the returned/persisted transcript keeps its extras.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return list<array{role: string, content: string|list<array<string, mixed>>}>
     */
    private static function stripMessageMeta(array $messages): array
    {
        return array_values(array_map(
            static function (array $m): array {
                $role = (string) ($m['role'] ?? 'user');
                $content = $m['content'] ?? '';
                if (is_string($content)) {
                    return ['role' => $role, 'content' => $content];
                }

                $cleanBlocks = [];
                if (is_array($content)) {
                    foreach (array_values($content) as $block) {
                        if (is_array($block)) {
                            unset($block['_malformed_json']);
                        }
                        $cleanBlocks[] = $block;
                    }
                }

                return [
                    'role' => $role,
                    'content' => $cleanBlocks,
                ];
            },
            $messages,
        ));
    }

    private function isDestructive(string $abilityName): bool
    {
        if (! function_exists('wp_get_ability')) {
            return false;
        }

        $ability = wp_get_ability($abilityName);
        if (! $ability) {
            return false;
        }

        $meta = $ability->get_meta();

        return ! empty($meta['annotations']['destructive']);
    }
}
