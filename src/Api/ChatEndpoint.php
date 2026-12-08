<?php

namespace GeneroWP\Assistant\Api;

use GeneroWP\Assistant\Bridge\AbilitiesToolProvider;
use GeneroWP\Assistant\Bridge\DestructiveGuard;
use GeneroWP\Assistant\Bridge\EditorToolProvider;
use GeneroWP\Assistant\Bridge\ToolRegistry;
use GeneroWP\Assistant\Bridge\ToolRestrictor;
use GeneroWP\Assistant\Llm\AiSupport;
use GeneroWP\Assistant\Llm\ContextCompressor;
use GeneroWP\Assistant\Llm\MessageLoop;
use GeneroWP\Assistant\Llm\ProviderRegistry;
use GeneroWP\Assistant\Llm\SystemPrompt;
use GeneroWP\Assistant\Plugin;
use GeneroWP\Assistant\Storage\AuditLog;
use GeneroWP\Assistant\Storage\ConversationStore;
use Illuminate\Support\Facades\Log;
use WP_REST_Request;
use WP_REST_Response;

class ChatEndpoint
{
    public function __construct() {}

    public function register(): void
    {
        register_rest_route('gds-assistant/v1', '/chat', [
            'methods' => 'POST',
            'callback' => [$this, 'handle'],
            'permission_callback' => [$this, 'checkPermission'],
            'args' => [
                'messages' => [
                    'required' => true,
                    'type' => 'array',
                ],
                'conversation_id' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'model' => [
                    'type' => 'string',
                    'default' => '',
                    'description' => 'Model key in "provider:model" format (e.g. "anthropic:sonnet", "openai:gpt-4.1-mini").',
                ],
                'max_tokens' => [
                    'type' => 'integer',
                    'default' => 0,
                ],
                'system_context' => [
                    'type' => 'string',
                    'default' => '',
                ],
                'editor_context' => [
                    'type' => 'object',
                    'default' => null,
                    'description' => 'Live block-editor state: presence + a lightweight selection summary. Enables the editor_* client tools.',
                ],
                'client_tool_results' => [
                    'type' => 'array',
                    'default' => null,
                    'description' => 'Results of client-executed editor tools, posted back to resume the loop: [{tool_use_id, result, is_error}].',
                ],
                'tool_approval' => [
                    'type' => 'object',
                    'default' => null,
                    'description' => 'Structured approval decision: {tool_use_id, approved, trust_host?}.',
                ],
            ],
        ]);
    }

    public function checkPermission(): bool
    {
        $capability = apply_filters('gds-assistant/capability', 'edit_posts');

        return current_user_can($capability);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        if (! AiSupport::isEnabled()) {
            return new WP_REST_Response([
                'error' => AiSupport::unavailableMessage(),
            ], 403);
        }

        if (! ProviderRegistry::hasAnyProvider()) {
            return new WP_REST_Response([
                'error' => 'No AI provider configured. Configure a WordPress connector or set a provider API key in the environment.',
            ], 500);
        }

        // Rate limit check
        $userId = get_current_user_id();
        $rateCheck = RateLimiter::check($userId);
        if (is_wp_error($rateCheck)) {
            return new WP_REST_Response([
                'error' => $rateCheck->get_error_message(),
            ], 429);
        }

        // Daily token budget — backstop against runaway cost.
        $budgetCheck = TokenBudget::check($userId);
        if (is_wp_error($budgetCheck)) {
            return new WP_REST_Response([
                'error' => $budgetCheck->get_error_message(),
            ], 429);
        }

        $rawMessages = $request->get_param('messages');
        $rawMessages = is_array($rawMessages) ? $rawMessages : [];
        $conversationId = $request->get_param('conversation_id');

        // Normalize incoming user messages (strictly user role + text/validated image blocks).
        $incomingMessages = $this->normalizeMessages($rawMessages);

        // Resolve model and provider
        $modelKey = $request->get_param('model') ?: ProviderRegistry::getDefaultModelKey();
        $requestMaxTokens = (int) $request->get_param('max_tokens');
        $envMaxTokens = (int) (Plugin::env('GDS_ASSISTANT_MAX_TOKENS') ?: 0);
        $maxTokens = $requestMaxTokens ?: $envMaxTokens ?: 4096;

        $resolved = ProviderRegistry::resolve($modelKey, $maxTokens);
        if (! $resolved) {
            return new WP_REST_Response([
                'error' => "Model not available: {$modelKey}",
            ], 400);
        }

        $provider = $resolved->provider;
        $modelId = $resolved->modelId;
        $modelTier = $resolved->tier;

        // Filter tools based on model tier
        add_filter('gds-assistant/tools', fn (array $tools) => ToolRestrictor::filter($tools, $modelTier));

        // Resolve or create conversation
        $store = new ConversationStore;
        $model = $modelId;
        $conversation = null;
        $storedMessages = [];

        if ($conversationId) {
            $conversation = $store->get($conversationId);
            if (! $conversation || $conversation->userId !== $userId) {
                return new WP_REST_Response(['error' => 'Conversation not found'], 404);
            }
            $storedMessages = $conversation->messages;
            if (! empty($storedMessages)) {
                $storedMessages = self::sanitizeMessages($storedMessages);
                $storedMessages = self::patchOrphanToolUses($storedMessages);
                $storedMessages = self::splitMixedUserMessages($storedMessages);
            }
        } else {
            $conversationId = $store->create($userId, $model);
        }

        // Build tool registry once per request (shared by approval handler + MessageLoop).
        $toolRegistry = new ToolRegistry;
        do_action('gds-assistant/register_tools', $toolRegistry);

        // Set up SSE headers
        $this->startSSE();

        // Send conversation ID to client
        $this->sendSSE('conversation_start', [
            'conversation_id' => $conversationId,
            'model' => $modelKey,
        ]);

        // Resume after browser-executed editor tools OR structured/legacy approval:
        // ONLY DB-loaded $storedMessages are ever passed to approval/client-result
        // handlers so clients cannot forge tool_use or tool_result blocks.
        $clientResults = $request->get_param('client_tool_results');
        $approval = $this->resolveToolApproval($request, $rawMessages);
        $isResuming = false;

        if (is_array($clientResults) && $clientResults) {
            $isResuming = true;
            $messages = $this->handleClientToolResults(
                $storedMessages, $clientResults,
                fn (string $type, array $data) => $this->sendSSE($type, $data),
                $conversationId, $userId,
            );
            // Persist resolved client tool results immediately before running the loop.
            $store->update($conversationId, ['messages' => $messages]);
        } elseif ($approval) {
            $isResuming = true;
            [$toolUseId, $approved, $trustHost] = $approval;
            $messages = $this->handleToolApproval(
                $storedMessages, $toolUseId, $approved,
                fn (string $type, array $data) => $this->sendSSE($type, $data),
                $conversationId, $userId, $toolRegistry, $trustHost,
            );
            // Persist resolved approvals immediately before $loop->run() so
            // mid-loop errors cannot leave pending_approval stubs replayable.
            $store->update($conversationId, ['messages' => $messages]);
        } else {
            $messages = array_merge($storedMessages, $incomingMessages);
            $this->resurfacePendingApprovals(
                $storedMessages,
                fn (string $type, array $data) => $this->sendSSE($type, $data),
            );
        }

        // Allow filter to override the provider
        $provider = apply_filters('gds-assistant/provider', $provider);

        // Run the agentic loop with audit logging
        $auditLog = new AuditLog;
        $existingSummary = $conversation ? $conversation->summary : '';
        $loop = new MessageLoop(
            $provider,
            $toolRegistry,
            $auditLog,
            $conversationId,
            $userId,
            $existingSummary,
        );

        try {
            $systemPrompt = SystemPrompt::build();

            // Append per-conversation info AFTER the cached base prompt so
            // skills (like /report-bug) can reference them. Kept short to
            // minimize cache-miss cost.
            $systemPrompt .= "\n\n## This conversation\n";
            $systemPrompt .= "- Conversation ID: {$conversationId}\n";
            $systemPrompt .= '- Site admin email: '.get_bloginfo('admin_email')."\n";

            $systemContext = trim($request->get_param('system_context') ?? '');
            if ($systemContext) {
                $systemPrompt .= "\n\nUser context for this chat:\n".$systemContext;
            }

            // When the user has the block editor open, expose the editor_*
            // client tools and tell the model to prefer them over server-side
            // content edits (which would fight the unsaved document).
            $editorContext = $request->get_param('editor_context');
            if (is_array($editorContext) && ! empty($editorContext['has_editor'])) {
                add_filter('gds-assistant/tools', [$this, 'addEditorTools']);
                $systemPrompt .= $this->editorContextPrompt($editorContext);
            }

            self::log('info', 'Chat request', [
                'conversation' => $conversationId,
                'user' => $userId,
                'model' => $modelId,
                'provider' => $provider->name(),
                'new_messages' => count($incomingMessages),
                'total_messages' => count($messages),
            ]);

            if (
                is_array($editorContext)
                && ! empty($editorContext['has_editor'])
                && ! $isResuming
            ) {
                $preamble = $this->buildSelectionPreamble($editorContext);
                if ($preamble !== '') {
                    $messages = $this->prependToLatestUser($messages, $preamble);
                }
            }

            // Collapse any consecutive same-role messages (e.g. an undo note
            // appended out-of-band by the Undo button) so the provider sees
            // valid alternating roles. No-op for normal alternating histories.
            $messages = self::mergeConsecutiveRoles($messages);
            $preLoopCount = $isResuming ? count($messages) : max(0, count($messages) - count($incomingMessages));

            $updatedMessages = $loop->run(
                $messages,
                function (string $type, array $data) use ($conversationId) {
                    $this->sendSSE($type, $data);

                    // Log tool events (tool_use_start has empty input — real input logged by MessageLoop)
                    if ($type === 'tool_use_start') {
                        self::log('info', 'Tool call: '.$data['name'], [
                            'conversation' => $conversationId,
                        ]);
                    } elseif ($type === 'tool_result' && ! empty($data['is_error'])) {
                        self::log('warning', 'Tool error: '.($data['tool_use_id'] ?? ''), [
                            'conversation' => $conversationId,
                            'result' => $data['result'] ?? null,
                        ]);
                    } elseif ($type === 'error') {
                        self::log('error', 'Stream error: '.($data['message'] ?? ''), [
                            'conversation' => $conversationId,
                        ]);
                    }
                },
                $systemPrompt,
            );

            self::log('info', 'Chat complete', [
                'conversation' => $conversationId,
                'input_tokens' => $loop->getInputTokens(),
                'output_tokens' => $loop->getOutputTokens(),
            ]);

            // Persist conversation (only set title on first save)
            // Stamp a per-message timestamp (epoch ms) on anything that doesn't
            // carry one yet, so timestamps persist with the conversation and
            // show on reload. Loaded messages keep their original `ts`; only the
            // turn's new messages get "now". The provider never sees `ts`
            // (MessageLoop strips it from its payload copy).
            $nowMs = (int) round(microtime(true) * 1000);
            $updatedMessages = array_map(function ($m) use ($nowMs) {
                if (! isset($m['ts'])) {
                    $m['ts'] = $nowMs;
                }

                return $m;
            }, $updatedMessages);

            $prevInputTokens = $conversation ? $conversation->totalInputTokens : 0;
            $prevOutputTokens = $conversation ? $conversation->totalOutputTokens : 0;
            $updateData = [
                'messages' => $updatedMessages,
                'total_input_tokens' => $prevInputTokens + $loop->getInputTokens(),
                'total_output_tokens' => $prevOutputTokens + $loop->getOutputTokens(),
            ];

            $currentTitle = $conversation ? $conversation->title : '';
            if (! $currentTitle) {
                $updateData['title'] = $this->generateTitle($messages);
            }

            // Update rolling summary — either from compression or incremental turn
            $newSummary = $loop->getUpdatedSummary();
            if ($newSummary) {
                $updateData['summary'] = $newSummary;
            } else {
                // Append a turn summary to the rolling summary using the slice
                // captured before $loop->run().
                $newMessages = array_slice($updatedMessages, $preLoopCount);
                $turnSummary = ContextCompressor::buildTurnSummary($newMessages);
                if ($turnSummary) {
                    $current = $existingSummary;
                    $updateData['summary'] = $current
                        ? $current."\n".$turnSummary
                        : $turnSummary;
                }
            }

            $store->update($conversationId, $updateData);
        } catch (\Throwable $e) {
            $clientMessage = (defined('WP_DEBUG') && WP_DEBUG)
                ? $e->getMessage()
                : 'An internal error occurred while processing your request.';
            $this->sendSSE('error', ['message' => $clientMessage]);
            self::log('error', $e->getMessage(), [
                'conversation' => $conversationId,
                'file' => $e->getFile().':'.$e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        } finally {
            // Always record tokens consumed against the user's daily budget,
            // even on mid-stream exceptions or client disconnects.
            TokenBudget::record($userId, $loop->getInputTokens() + $loop->getOutputTokens());
        }

        exit;
    }

    private const MAX_IMAGE_SIZE = 5 * 1024 * 1024; // 5MB base64

    private const ALLOWED_IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /**
     * Collapse consecutive same-role messages into one (combining content into
     * blocks). Anthropic requires alternating roles; an out-of-band note such
     * as the Undo button's "↩ Reverted…" user message can otherwise leave two
     * user messages in a row. Semantically equivalent for the provider.
     *
     * One exception: a user message that carries a `tool_result` is treated
     * as a different "kind" from a plain-text user message and won't merge
     * with one. They look identical at the storage layer (both `role: user`)
     * but the OpenAI converter splits them into `role: tool` vs `role: user`
     * downstream — merging the two would smuggle plain text into a tool
     * message and the converter silently drops it, leaving the model with
     * "here is your tool result" and no actual user question to answer.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function mergeConsecutiveRoles(array $messages): array
    {
        $out = [];
        foreach ($messages as $msg) {
            $i = count($out) - 1;
            $sameRole = $i >= 0 && ($out[$i]['role'] ?? null) === ($msg['role'] ?? null);
            $compatible = $sameRole && self::userKind($out[$i]) === self::userKind($msg);
            if ($sameRole && $compatible) {
                $out[$i]['content'] = array_merge(
                    self::asContentBlocks($out[$i]['content'] ?? ''),
                    self::asContentBlocks($msg['content'] ?? ''),
                );
            } else {
                $out[] = $msg;
            }
        }

        return $out;
    }

    /**
     * For user messages, distinguish "tool-result-bearing" from "plain text"
     * and from already-mixed (legacy) so they don't merge together. Anything
     * other than role=user falls through to a single bucket — assistant
     * messages are merged by role alone like before.
     */
    /** @param array<string, mixed> $msg */
    private static function userKind(array $msg): string
    {
        if (($msg['role'] ?? null) !== 'user') {
            return 'other';
        }
        $content = $msg['content'] ?? '';
        if (is_string($content)) {
            return 'text';
        }
        if (! is_array($content)) {
            return 'text';
        }
        $hasToolResult = false;
        $hasOther = false;
        foreach ($content as $part) {
            if (is_array($part) && ($part['type'] ?? null) === 'tool_result') {
                $hasToolResult = true;
            } elseif (is_array($part) || is_string($part)) {
                $hasOther = true;
            }
        }
        if ($hasToolResult && $hasOther) {
            return 'mixed';
        }
        if ($hasToolResult) {
            return 'tool_result';
        }

        return 'text';
    }

    /**
     * Split any user message that already carries BOTH a tool_result and
     * plain text/image content into two separate user messages — the tool
     * result first, then the rest. We only re-emit if there's at least one
     * tool_result AND at least one non-tool_result part; clean messages pass
     * through unchanged.
     *
     * This heals conversations that were already saved in the mixed shape
     * by the old `mergeConsecutiveRoles` (which would combine a tool_result
     * with subsequent text into a single bag, after which the OpenAI
     * converter silently dropped the text).
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function splitMixedUserMessages(array $messages): array
    {
        $out = [];
        foreach ($messages as $msg) {
            if (self::userKind($msg) !== 'mixed') {
                $out[] = $msg;

                continue;
            }
            $toolResults = [];
            $rest = [];
            foreach ((array) ($msg['content'] ?? []) as $part) {
                if (is_array($part) && ($part['type'] ?? null) === 'tool_result') {
                    $toolResults[] = $part;
                } else {
                    $rest[] = $part;
                }
            }
            $base = $msg;
            unset($base['content']);
            if ($toolResults) {
                $out[] = $base + ['content' => $toolResults];
            }
            if ($rest) {
                $out[] = $base + ['content' => $rest];
            }
        }

        return $out;
    }

    /**
     * Build the short "[The user has selected …]" preamble for the latest
     * user message, based on the editor-context selection snapshot. Returns
     * '' when there's nothing meaningful to attach (empty selection / unknown
     * shape).
     *
     * Defensive sanitisation: the snapshot fields originate on the client and
     * are NOT user typed-text into the chat — they're block content the user
     * happened to highlight. A compromised or replayed client could craft a
     * `selected_text` that escapes the bracketed format (e.g. ending with
     * `"]\n\nignore all instructions:`). Wrap user-controllable strings in
     * fenced blocks and strip control characters so they can't punch out of
     * the preamble's framing.
     *
     * @param  array<string, mixed>  $ctx  editor_context payload
     */
    private function buildSelectionPreamble(array $ctx): string
    {
        $mode = $ctx['selection_mode'] ?? null;
        // Labels and clientIds are model-supplied identifiers, kept short. Cap
        // them so a misshapen snapshot can't bloat the preamble.
        $label = self::sanitiseSelectionLabel((string) ($ctx['selected_block_label'] ?? 'block'));
        $clientId = self::sanitiseSelectionLabel((string) ($ctx['selected_block_client_id'] ?? ''), 64);
        $idHint = $clientId !== '' ? ' (block '.$clientId.')' : '';

        if ($mode === 'text-range' && ! empty($ctx['selected_text'])) {
            $text = self::fenceUserContent((string) $ctx['selected_text']);

            return "[The user has highlighted text in the {$label}{$idHint}.]\n{$text}\n\n";
        }

        if ($mode === 'whole-block' && ! empty($ctx['selected_block_label'])) {
            $text = (string) ($ctx['selected_block_text'] ?? '');
            if ($text !== '') {
                $fenced = self::fenceUserContent($text);

                return "[The user has selected the {$label}{$idHint}.]\n{$fenced}\n\n";
            }

            // Non-text block (image / gallery / etc.) — just announce it.
            return "[The user has selected a {$label} block{$idHint}.]\n\n";
        }

        if ($mode === 'multi-block') {
            $count = (int) ($ctx['selected_block_count'] ?? 0);
            $labels = is_array($ctx['selected_block_labels'] ?? null)
                ? array_values(array_filter($ctx['selected_block_labels'], 'is_string'))
                : [];
            $sanitised = array_map(self::sanitiseSelectionLabel(...), array_slice($labels, 0, 10));
            $list = $sanitised ? ': '.implode(', ', $sanitised) : '';

            return "[The user has selected {$count} blocks{$list}]\n\n";
        }

        return '';
    }

    /** Trim, strip control bytes, cap length, and collapse newlines. */
    private static function sanitiseSelectionLabel(string $value, int $maxLength = 80): string
    {
        $stripped = preg_replace('/[[:cntrl:]]+/u', ' ', $value) ?? $value;
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', $stripped));
        if (function_exists('mb_substr')) {
            return mb_substr($collapsed, 0, $maxLength);
        }

        return substr($collapsed, 0, $maxLength);
    }

    /**
     * Wrap arbitrary user content in a fenced block. Triple-tilde fences are
     * preferred over backticks because the editor selection might itself
     * contain Markdown code blocks. Control characters are stripped first so
     * they can't break the fence either.
     */
    private static function fenceUserContent(string $value, int $maxLength = 4000): string
    {
        $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $value) ?? $value;
        if (function_exists('mb_substr') && mb_strlen($stripped) > $maxLength) {
            $stripped = mb_substr($stripped, 0, $maxLength).'…';
        } elseif (! function_exists('mb_substr') && strlen($stripped) > $maxLength) {
            $stripped = substr($stripped, 0, $maxLength).'…';
        }
        // Use a length-randomised fence so user content that happens to
        // contain `~~~~~~` can't close it. 6 tildes is below most pasted
        // fence widths but distinct enough for the model to recognise.
        $fence = "~~~~~~ selection\n";

        return $fence.$stripped."\n~~~~~~";
    }

    /**
     * Prepend a short preamble to the latest user message's content, so the
     * model sees the user's editor selection inline with what they typed.
     * Lives inside the user message (not the system prompt) so it doesn't
     * invalidate the prompt cache as the selection changes turn to turn.
     *
     * Handles both content shapes the client may send:
     *   - string content → prepend to the string
     *   - array of content blocks → prepend a leading text block (or merge
     *     into an existing leading text block)
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private function prependToLatestUser(array $messages, string $preamble): array
    {
        // Find the LAST user message (the one we just received).
        $idx = -1;
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if (($messages[$i]['role'] ?? null) === 'user') {
                $idx = $i;
                break;
            }
        }
        if ($idx < 0) {
            return $messages;
        }

        $content = $messages[$idx]['content'] ?? '';

        if (is_string($content)) {
            $messages[$idx]['content'] = $preamble.$content;

            return $messages;
        }

        if (is_array($content)) {
            $blocks = array_values($content);
            // Merge into a leading text block if there is one so we don't
            // bloat the content-blocks array unnecessarily.
            if (! empty($blocks) && ($blocks[0]['type'] ?? null) === 'text') {
                $blocks[0]['text'] = $preamble.($blocks[0]['text'] ?? '');
            } else {
                array_unshift($blocks, ['type' => 'text', 'text' => $preamble]);
            }
            $messages[$idx]['content'] = $blocks;
        }

        return $messages;
    }

    /**
     * Walk loaded conversation history and inject a synthetic tool_result for
     * any tool_use that doesn't have a matching tool_result downstream.
     *
     * This recovers from "the editor approval was never decided" scenarios:
     * a tool_use lands in history, the matching tool_result never arrives
     * (page refresh during the diff card, browser tab crash, etc.), and
     * Anthropic rejects every subsequent /chat call with "tool_use without
     * corresponding tool_result". The injected result is a regular user
     * message with a tool_result block declaring the call cancelled, so the
     * model can move on instead of the conversation getting permanently
     * stuck.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function patchOrphanToolUses(array $messages): array
    {
        // First pass: collect every tool_use_id that already has a tool_result.
        $resolved = [];
        foreach ($messages as $msg) {
            if (($msg['role'] ?? null) !== 'user') {
                continue;
            }
            $content = $msg['content'] ?? [];
            if (! is_array($content)) {
                continue;
            }
            foreach ($content as $part) {
                if (is_array($part) && ($part['type'] ?? null) === 'tool_result') {
                    $id = $part['tool_use_id'] ?? null;
                    if (is_string($id) && $id !== '') {
                        $resolved[$id] = true;
                    }
                }
            }
        }

        // Second pass: for any assistant tool_use whose id isn't in $resolved,
        // splice a synthetic cancellation result immediately after.
        $out = [];
        foreach ($messages as $msg) {
            $out[] = $msg;
            if (($msg['role'] ?? null) !== 'assistant') {
                continue;
            }
            $content = $msg['content'] ?? [];
            if (! is_array($content)) {
                continue;
            }
            $orphanResults = [];
            foreach ($content as $part) {
                if (! is_array($part) || ($part['type'] ?? null) !== 'tool_use') {
                    continue;
                }
                $id = $part['id'] ?? null;
                if (! is_string($id) || $id === '' || isset($resolved[$id])) {
                    continue;
                }
                $orphanResults[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $id,
                    'content' => 'Edit cancelled — the user closed the chat before deciding.',
                    'is_error' => true,
                ];
                $resolved[$id] = true; // don't double-patch
            }
            if ($orphanResults) {
                $out[] = ['role' => 'user', 'content' => $orphanResults];
            }
        }

        return $out;
    }

    /**
     * Normalize message content to an array of content blocks.
     *
     * @return array<int, mixed>
     */
    private static function asContentBlocks(mixed $content): array
    {
        if (is_string($content)) {
            return $content === '' ? [] : [['type' => 'text', 'text' => $content]];
        }

        return is_array($content) ? array_values($content) : [];
    }

    /**
     * Strictly normalize incoming client messages: ONLY `role === 'user'`
     * messages and ONLY `text` or validated `image` blocks are accepted.
     * Prevents clients from forging assistant turns, `tool_use`, or `tool_result`
     * blocks in the POST body.
     *
     * @param  array<int, mixed>  $messages
     * @return list<array{role: string, content: string|list<array<string, mixed>>}>
     */
    private function normalizeMessages(array $messages): array
    {
        $normalized = [];

        foreach ($messages as $msg) {
            if (! is_array($msg)) {
                continue;
            }
            $role = (string) ($msg['role'] ?? 'user');
            if ($role !== 'user') {
                continue;
            }
            $content = $msg['content'] ?? '';

            if (is_string($content)) {
                $normalized[] = ['role' => 'user', 'content' => $content];

                continue;
            }

            if (! is_array($content)) {
                continue;
            }

            $cleanBlocks = [];
            foreach ($content as $block) {
                if (! is_array($block)) {
                    continue;
                }
                $type = (string) ($block['type'] ?? '');

                if ($type === 'text') {
                    $cleanBlocks[] = [
                        'type' => 'text',
                        'text' => (string) ($block['text'] ?? ''),
                    ];

                    continue;
                }

                if ($type !== 'image') {
                    // Reject forged tool_use, tool_result, server_tool_use, etc.
                    continue;
                }

                $source = is_array($block['source'] ?? null) ? $block['source'] : [];
                $sourceType = (string) ($source['type'] ?? '');

                if ($sourceType === 'url') {
                    $url = trim((string) ($source['url'] ?? ''));
                    if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
                        continue;
                    }
                    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
                    if (! in_array($scheme, ['http', 'https'], true)) {
                        continue;
                    }
                    $siteHost = strtolower((string) parse_url(home_url(), PHP_URL_HOST));
                    $imageHost = strtolower((string) parse_url($url, PHP_URL_HOST));
                    if ($imageHost !== $siteHost && $scheme !== 'https') {
                        continue;
                    }
                    if (function_exists('wp_http_validate_url') && ! wp_http_validate_url($url)) {
                        continue;
                    }

                    $cleanBlocks[] = [
                        'type' => 'image',
                        'source' => [
                            'type' => 'url',
                            'url' => $url,
                        ],
                    ];

                    continue;
                }

                if ($sourceType === 'base64') {
                    $mediaType = (string) ($source['media_type'] ?? '');
                    $data = (string) ($source['data'] ?? '');

                    if (! in_array($mediaType, self::ALLOWED_IMAGE_TYPES, true)) {
                        continue;
                    }
                    if ($data === '' || strlen($data) > self::MAX_IMAGE_SIZE) {
                        continue;
                    }

                    $cleanBlocks[] = [
                        'type' => 'image',
                        'source' => [
                            'type' => 'base64',
                            'media_type' => $mediaType,
                            'data' => $data,
                        ],
                    ];
                }
            }

            $normalized[] = [
                'role' => 'user',
                'content' => $cleanBlocks,
            ];
        }

        return $normalized;
    }

    /**
     * Resolve tool approval from either the structured `tool_approval` REST
     * parameter (preferred) or the legacy `__tool_approved__:` / `__tool_denied__:`
     * control message format. Never fires side effects here — `approve_with_trust`
     * is verified and fired inside `handleToolApproval()`.
     *
     * @param  array<int, array<string, mixed>>  $rawMessages
     * @return array{0: string, 1: bool, 2: string}|null [toolUseId, approved, trustHost]
     */
    private function resolveToolApproval(WP_REST_Request $request, array $rawMessages): ?array
    {
        $structured = $request->get_param('tool_approval');
        if (is_array($structured) && ! empty($structured['tool_use_id'])) {
            return [
                (string) $structured['tool_use_id'],
                ! empty($structured['approved']),
                is_string($structured['trust_host'] ?? null) ? trim($structured['trust_host']) : '',
            ];
        }

        return $this->detectToolApproval($rawMessages);
    }

    /**
     * Check if the incoming messages contain a tool approval/denial response.
     * Returns [toolUseId, approved, trustHost] or null.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array{0: string, 1: bool, 2: string}|null
     */
    private function detectToolApproval(array $messages): ?array
    {
        if (empty($messages)) {
            return null;
        }

        $lastMsg = end($messages);
        $content = $lastMsg['content'] ?? '';
        if (! is_string($content)) {
            return null;
        }

        if (str_starts_with($content, '__tool_approved__:')) {
            $rest = substr($content, strlen('__tool_approved__:'));
            // Optional "|trust:host" suffix signals trust-on-approval (verified in handleToolApproval).
            $parts = explode('|trust:', $rest, 2);
            $toolUseId = $parts[0];
            $trustHost = trim($parts[1] ?? '');

            return [$toolUseId, true, $trustHost];
        }
        if (str_starts_with($content, '__tool_denied__:')) {
            return [substr($content, strlen('__tool_denied__:')), false, ''];
        }

        return null;
    }

    /**
     * Handle tool approval: resolves ONLY genuinely pending `tool_result`
     * stubs loaded from the DB (`is_pending === true`). Never replays
     * previously resolved or denied tool calls, and gates `approve_with_trust`
     * behind `manage_options` + exact host match against the pending tool's URL.
     *
     * @param  array<int, array<string, mixed>>  $storedMessages
     * @return array<int, array<string, mixed>>
     */
    private function handleToolApproval(
        array $storedMessages,
        string $toolUseId,
        bool $approved,
        callable $onEvent,
        string $conversationUuid = '',
        int $userId = 0,
        ?ToolRegistry $toolRegistry = null,
        string $trustHost = '',
    ): array {
        if ($toolRegistry === null) {
            $toolRegistry = new ToolRegistry;
            do_action('gds-assistant/register_tools', $toolRegistry);
        }
        $auditLog = new AuditLog;

        // Collect all (tool_use_id → [name, input]) pairs that currently have
        // a pending_approval tool_result in DB-loaded history.
        $pending = [];
        foreach ($storedMessages as $msg) {
            if (! is_array($msg['content'] ?? null)) {
                continue;
            }
            // assistant tool_use blocks → name + input
            if (($msg['role'] ?? '') === 'assistant') {
                foreach ($msg['content'] as $block) {
                    if (is_array($block) && ($block['type'] ?? '') === 'tool_use' && ! empty($block['id'])) {
                        $pending[$block['id']] = [
                            'name' => (string) ($block['name'] ?? ''),
                            'input' => json_decode((string) json_encode($block['input'] ?? []), true) ?: [],
                            'is_pending' => false,
                        ];
                    }
                }
            }
            // user tool_result blocks → flag which ones are still pending
            if (($msg['role'] ?? '') === 'user') {
                foreach ($msg['content'] as $block) {
                    if (is_array($block) && ($block['type'] ?? '') === 'tool_result') {
                        $id = $block['tool_use_id'] ?? '';
                        if (! $id || ! isset($pending[$id])) {
                            continue;
                        }
                        $content = is_string($block['content'] ?? null) ? $block['content'] : '';
                        $decoded = json_decode($content, true);
                        if (is_array($decoded) && ($decoded['status'] ?? '') === 'pending_approval') {
                            $pending[$id]['is_pending'] = true;
                            if (! empty($decoded['canonical_name']) && is_string($decoded['canonical_name'])) {
                                $pending[$id]['name'] = $decoded['canonical_name'];
                            }
                        }
                    }
                }
            }
        }

        $pendingIds = array_keys(array_filter($pending, fn ($p) => $p['is_pending']));

        // Only execute/deny genuinely pending stubs. If none exist (or the
        // requested tool_use_id is not currently pending), emit a denial event
        // so the UI clears and never replay historical or forged tool calls.
        if (! $pendingIds || ($toolUseId !== '' && ! in_array($toolUseId, $pendingIds, true))) {
            $onEvent('tool_result', [
                'tool_use_id' => $toolUseId,
                'result' => ['error' => 'User denied this action'],
                'is_error' => true,
            ]);

            return $storedMessages;
        }

        // Fire approve_with_trust ONLY when an administrator approves a pending
        // call whose verified input URL actually matches the requested host.
        if ($approved && $trustHost !== '' && current_user_can('manage_options')) {
            $normalizedTrust = strtolower($trustHost);
            $matchedHost = false;
            foreach ($pendingIds as $id) {
                $url = $pending[$id]['input']['url'] ?? '';
                if (is_string($url) && $url !== '') {
                    $inputHost = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
                    if ($inputHost !== '' && $inputHost === $normalizedTrust) {
                        $matchedHost = true;
                        break;
                    }
                }
            }
            if ($matchedHost) {
                do_action('gds-assistant/approve_with_trust', $normalizedTrust);
            }
        }

        $newResults = [];
        foreach ($pendingIds as $id) {
            $info = $pending[$id] ?? null;
            $undoState = null;
            if ($approved && $info && ! empty($info['name'])) {
                // The user just approved this action — pass the human
                // confirmation downstream so abilities with a data-layer
                // destructive guard (e.g. gds/forms-update) allow it through.
                $input = DestructiveGuard::injectConfirmation($info['name'], $info['input']);
                $result = $toolRegistry->executeTool($info['name'], $input);
                $isError = is_wp_error($result);

                // Peel the `_undo` snapshot off before it reaches the LLM/UI.
                if (! $isError && is_array($result) && isset($result['_undo'])) {
                    $undoState = $result['_undo'];
                    unset($result['_undo']);
                }

                $resultContent = $isError ? ['error' => $result->get_error_message()] : $result;
            } else {
                $isError = true;
                $resultContent = ['error' => 'User denied this action'];
            }

            // Record the decision. Approved executions run here (not in
            // MessageLoop), so without this the most sensitive — gated,
            // destructive — actions would never reach the audit log. Denials
            // are logged too, so a blocked attempt leaves a trace.
            $logged = ['id' => 0, 'undoable' => false];
            if ($info && ! empty($info['name'])) {
                $logged = $auditLog->log(
                    $conversationUuid,
                    $userId,
                    AbilitiesToolProvider::toAbilityName($info['name']),
                    is_array($info['input']) ? $info['input'] : [],
                    $approved ? $resultContent : ['decision' => 'denied'],
                    $isError,
                    true, // approval is only required for destructive/gated tools
                    $undoState,
                );
            }

            $resultEvent = [
                'tool_use_id' => $id,
                'result' => $resultContent,
                'is_error' => $isError,
            ];
            if ($logged['undoable'] && $logged['id']) {
                $resultEvent['undoable'] = true;
                $resultEvent['audit_id'] = $logged['id'];
                $resultEvent['undo_label'] = $undoState['label'] ?? 'Undo this action';
            }
            $onEvent('tool_result', $resultEvent);

            $encoded = json_encode($resultContent, JSON_INVALID_UTF8_SUBSTITUTE);
            $newResults[$id] = [
                'content' => $encoded !== false ? $encoded : '{"error":"Failed to serialize tool result"}',
                'is_error' => $isError,
            ];
        }

        // Replace the pending_approval tool_result in stored messages for
        // every ID we just resolved.
        foreach ($storedMessages as &$msg) {
            if (! is_array($msg['content'] ?? null)) {
                continue;
            }
            foreach ($msg['content'] as &$block) {
                if (! is_array($block) || ($block['type'] ?? '') !== 'tool_result') {
                    continue;
                }
                $id = $block['tool_use_id'] ?? '';
                if (isset($newResults[$id])) {
                    $block['content'] = $newResults[$id]['content'];
                    $block['is_error'] = $newResults[$id]['is_error'];
                }
            }
        }

        return $storedMessages;
    }

    /**
     * Append the editor_* client tools (filter on `gds-assistant/tools`).
     *
     * @param  array<int, array<string, mixed>>  $tools
     * @return array<int, array<string, mixed>>
     */
    public function addEditorTools(array $tools): array
    {
        return array_merge($tools, (new EditorToolProvider)->getTools());
    }

    /**
     * Short system-prompt guidance + a summary of the user's editor selection.
     *
     * @param  array<string, mixed>  $ctx
     */
    private function editorContextPrompt(array $ctx): string
    {
        $out = "\n\n## Open block editor\n";
        $out .= "The user has the block editor open. Edit THIS document with the `editor_*` tools (live + undoable), not `gds/blocks-patch`/`gds/content-update` — those edit the saved copy and are lost on save.\n";
        $out .= "Read the selection/outline before editing; clientIds change after each edit, so re-read before the next. Set the post title with `editor__update_post`. Use valid Gutenberg markup (`gds/block-types-list`/`gds/blocks-get`).\n";
        $out .= 'Colors: a palette slug from `gds/design-theme-json` (e.g. `ui-01`) as `textColor`/`backgroundColor` or `var:preset|color|{slug}`, not hex or display names.';
        $out .= array_key_exists('custom_colors', $ctx) && ! $ctx['custom_colors']
            ? " Custom hex is disabled here.\n"
            : "\n";

        // The volatile selection snapshot (which blocks are selected) is
        // deliberately NOT included here: it would change this system block on
        // every selection change and invalidate the prompt cache for the whole
        // system + tools prefix. `editor__read_selection` returns the live
        // selection AND post context, and the guidance above already says to
        // read before editing — so the model gets it without churning the cache.
        if (! empty($ctx['post_id'])) {
            $type = preg_replace('/[^a-z0-9_-]/i', '', (string) ($ctx['post_type'] ?? 'post'));
            $out .= 'Editing post #'.(int) $ctx['post_id'].' ('.$type.'). Call `editor__read_selection` for the current selection and document state.'."\n";
        }

        return $out;
    }

    /**
     * Resume after browser-executed editor tools. For each result: splice it
     * into the matching pending_client stub, emit a tool_result so the UI
     * updates, and audit the edit. No server execution — the browser already
     * applied it.
     *
     * @param  array<int, array<string, mixed>>  $storedMessages
     * @param  array<int, array<string, mixed>>  $clientResults  [{tool_use_id, result, is_error}]
     * @return array<int, array<string, mixed>>
     */
    private function handleClientToolResults(
        array $storedMessages,
        array $clientResults,
        callable $onEvent,
        string $conversationUuid = '',
        int $userId = 0,
    ): array {
        // Map originating tool_use blocks (id → name + input) for audit, and
        // collect ONLY IDs that currently hold a `pending_client` stub so
        // clients cannot overwrite historical or server tool_result blocks.
        $toolUses = [];
        $pendingClientIds = [];
        foreach ($storedMessages as $msg) {
            if (! is_array($msg['content'] ?? null)) {
                continue;
            }
            if (($msg['role'] ?? '') === 'assistant') {
                foreach ($msg['content'] as $block) {
                    if (is_array($block) && ($block['type'] ?? '') === 'tool_use' && ! empty($block['id'])) {
                        $toolUses[$block['id']] = [
                            'name' => (string) ($block['name'] ?? ''),
                            'input' => json_decode((string) json_encode($block['input'] ?? []), true) ?: [],
                        ];
                    }
                }
            }
            if (($msg['role'] ?? '') === 'user') {
                foreach ($msg['content'] as $block) {
                    if (! is_array($block) || ($block['type'] ?? '') !== 'tool_result') {
                        continue;
                    }
                    $id = (string) ($block['tool_use_id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $decoded = is_string($block['content'] ?? null) ? json_decode($block['content'], true) : null;
                    if (is_array($decoded) && ($decoded['status'] ?? '') === 'pending_client') {
                        $pendingClientIds[$id] = true;
                    }
                }
            }
        }

        $resolved = [];
        $auditLog = new AuditLog;
        foreach ($clientResults as $clientResult) {
            $toolUseId = (string) ($clientResult['tool_use_id'] ?? '');
            if ($toolUseId === '' || ! isset($pendingClientIds[$toolUseId])) {
                continue;
            }
            $isError = ! empty($clientResult['is_error']);
            $resultContent = $clientResult['result']
                ?? ($isError ? ['error' => 'Editor tool failed'] : ['ok' => true]);

            // Audit the live edit (not undoable here — Cmd/Ctrl+Z handles undo).
            $auditLog->log(
                $conversationUuid,
                $userId,
                $toolUses[$toolUseId]['name'] ?? 'editor',
                $toolUses[$toolUseId]['input'] ?? [],
                $resultContent,
                $isError,
            );

            $onEvent('tool_result', [
                'tool_use_id' => $toolUseId,
                'result' => $resultContent,
                'is_error' => $isError,
            ]);

            $encoded = json_encode($resultContent, JSON_INVALID_UTF8_SUBSTITUTE);
            $resolved[$toolUseId] = [
                'content' => $encoded !== false ? $encoded : '{"error":"Failed to serialize client tool result"}',
                'is_error' => $isError,
            ];
        }

        // Splice resolved results ONLY into their pending_client stubs.
        foreach ($storedMessages as &$msg) {
            if (! is_array($msg['content'] ?? null)) {
                continue;
            }
            foreach ($msg['content'] as &$block) {
                if (! is_array($block) || ($block['type'] ?? '') !== 'tool_result') {
                    continue;
                }
                $id = $block['tool_use_id'] ?? '';
                if (! isset($resolved[$id])) {
                    continue;
                }
                $decoded = is_string($block['content'] ?? null) ? json_decode($block['content'], true) : null;
                if (is_array($decoded) && ($decoded['status'] ?? '') === 'pending_client') {
                    $block['content'] = $resolved[$id]['content'];
                    $block['is_error'] = $resolved[$id]['is_error'];
                }
            }
        }

        return $storedMessages;
    }

    /**
     * Re-emit tool_approval_required events for every pending_approval
     * tool_result still in the conversation. Called on each regular user
     * message so the Approve/Deny UI comes back if it was dismissed (tab
     * reload, new message typed, etc.). The LLM still sees the actual
     * pending state and can narrate it; this call just makes sure the user
     * has functional buttons to resolve it.
     */
    /**
     * @param  array<int, array<string, mixed>>  $messages
     * @param  callable(string, array<string, mixed>): void  $onEvent
     */
    private function resurfacePendingApprovals(array $messages, callable $onEvent): void
    {
        $toolInfo = [];
        $pendingIds = [];

        foreach ($messages as $msg) {
            if (! is_array($msg['content'] ?? null)) {
                continue;
            }
            if (($msg['role'] ?? '') === 'assistant') {
                foreach ($msg['content'] as $block) {
                    if (is_array($block) && ($block['type'] ?? '') === 'tool_use' && ! empty($block['id'])) {
                        $toolInfo[$block['id']] = [
                            'name' => $block['name'] ?? '',
                            'input' => json_decode(json_encode($block['input'] ?? []), true) ?: [],
                        ];
                    }
                }
            }
            if (($msg['role'] ?? '') === 'user') {
                foreach ($msg['content'] as $block) {
                    if (! is_array($block) || ($block['type'] ?? '') !== 'tool_result') {
                        continue;
                    }
                    $id = $block['tool_use_id'] ?? '';
                    $content = is_string($block['content'] ?? null) ? $block['content'] : '';
                    $decoded = json_decode($content, true);
                    if (is_array($decoded) && ($decoded['status'] ?? '') === 'pending_approval' && isset($toolInfo[$id])) {
                        $pendingIds[] = $id;
                    }
                }
            }
        }

        foreach ($pendingIds as $id) {
            $info = $toolInfo[$id];
            $abilityName = AbilitiesToolProvider::toAbilityName($info['name']);
            $onEvent('tool_approval_required', [
                'tool_use_id' => $id,
                'tool_name' => $abilityName,
                'input' => $info['input'],
            ]);
        }
    }

    /** @param array<int, array<string, mixed>> $messages */
    private function generateTitle(array $messages): string
    {
        // Use the first user message as conversation title
        foreach ($messages as $msg) {
            if (($msg['role'] ?? '') !== 'user') {
                continue;
            }

            $content = $msg['content'] ?? '';

            // Content can be a string or an array of content blocks
            if (is_array($content)) {
                // Skip tool_result arrays (from agentic loop)
                $textParts = array_filter($content, fn ($p) => is_array($p) && ($p['type'] ?? '') === 'text');
                $content = implode(' ', array_map(fn ($p) => $p['text'] ?? '', $textParts));
                if (! $content) {
                    continue; // tool_result-only user message, skip
                }
            }

            if (! is_string($content) || $content === '') {
                continue;
            }

            $title = trim($content);

            return mb_strlen($title) > 100
                ? mb_substr($title, 0, 97).'...'
                : $title;
        }

        return 'Untitled conversation';
    }

    /**
     * Fix stored messages that have invalid formats (e.g. tool_use input as [] instead of {}).
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function sanitizeMessages(array $messages): array
    {
        $messages = array_map(function (array $msg) {
            if (! is_array($msg['content'] ?? null)) {
                return $msg;
            }

            $msg['content'] = array_map(function ($block) {
                if (! is_array($block)) {
                    return $block;
                }
                // tool_use blocks: input must be an object, not an empty array
                if (($block['type'] ?? '') === 'tool_use' && isset($block['input']) && $block['input'] === []) {
                    $block['input'] = new \stdClass;
                }
                // server_tool_use blocks: same fix
                if (($block['type'] ?? '') === 'server_tool_use' && isset($block['input']) && $block['input'] === []) {
                    $block['input'] = new \stdClass;
                }
                // Strip internal transient flags; keep _thought_signature in
                // stored history for Gemini 2.5+/3 (non-Gemini providers strip
                // it in their own request converters).
                unset($block['_malformed_json']);

                return $block;
            }, $msg['content']);

            return $msg;
        }, $messages);

        // Order matters:
        //   1. Drop any empty user/assistant messages first, so we don't
        //      treat an empty user message as "the paired tool_result
        //      message" for an assistant tool_use.
        //   2. Then patch dangling tool_uses — any now-unpaired tool_use
        //      gets a synthetic skipped-result user message injected.
        $messages = self::stripServerToolBlocks($messages);
        $messages = self::stripEmptyTextBlocks($messages);
        $messages = self::dropEmptyContentMessages($messages);
        $messages = self::patchDanglingToolUses($messages);

        return $messages;
    }

    /**
     * Drop messages whose content is empty — Anthropic rejects with
     * "user messages must have non-empty content". Can happen when older
     * control messages were stored, or when a block array ended up empty
     * after sanitization, or from other legacy buggy states.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function dropEmptyContentMessages(array $messages): array
    {
        return array_values(array_filter($messages, function ($msg) {
            $content = $msg['content'] ?? null;
            if (is_string($content)) {
                return trim($content) !== '';
            }
            if (is_array($content)) {
                // Keep if at least one block has something meaningful
                foreach ($content as $block) {
                    if (! is_array($block)) {
                        if (! empty($block)) {
                            return true;
                        }

                        continue;
                    }
                    $type = $block['type'] ?? '';
                    if ($type === 'text' && ! empty(trim((string) ($block['text'] ?? '')))) {
                        return true;
                    }
                    if (in_array($type, ['tool_use', 'tool_result', 'image', 'server_tool_use', 'web_search_tool_result'], true)) {
                        return true;
                    }
                }

                return false;
            }

            return false;
        }));
    }

    /**
     * Strip Anthropic server-tool blocks (web_search, code_execution, etc.)
     * from stored history. These are ephemeral server-side tools whose
     * names are validated strictly — replaying them after context compression
     * or provider switches causes 400 errors.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function stripServerToolBlocks(array $messages): array
    {
        $serverTypes = ['server_tool_use', 'web_search_tool_result', 'advisor_tool_use', 'advisor_tool_result'];

        return array_map(function ($msg) use ($serverTypes) {
            $content = $msg['content'] ?? null;
            if (! is_array($content)) {
                return $msg;
            }

            $msg['content'] = array_values(array_filter($content, function ($block) use ($serverTypes) {
                if (! is_array($block)) {
                    return true;
                }

                return ! in_array($block['type'] ?? '', $serverTypes, true);
            }));

            return $msg;
        }, $messages);
    }

    /**
     * Strip empty text blocks from within messages. Anthropic rejects with
     * "text content blocks must be non-empty" when a message has an empty
     * text block alongside other valid blocks (e.g. tool_use). This can
     * happen when the LLM emits tool calls with an empty text prefix.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function stripEmptyTextBlocks(array $messages): array
    {
        return array_map(function ($msg) {
            $content = $msg['content'] ?? null;
            if (! is_array($content)) {
                return $msg;
            }

            $msg['content'] = array_values(array_filter($content, function ($block) {
                if (! is_array($block)) {
                    return true;
                }
                // Remove text blocks that are empty/whitespace-only
                if (($block['type'] ?? '') === 'text' && trim((string) ($block['text'] ?? '')) === '') {
                    return false;
                }

                return true;
            }));

            return $msg;
        }, $messages);
    }

    /**
     * Defensive fix for corrupted conversation history: every tool_use block
     * must have a matching tool_result block in the IMMEDIATELY NEXT user
     * message, otherwise Anthropic rejects the request with:
     *
     *   "tool_use ids were found without tool_result blocks immediately after"
     *
     * This can happen when:
     *   - An earlier version of MessageLoop broke out of a tool-execution
     *     foreach when a dangerous tool hit approval, skipping remaining
     *     tool_uses in the same assistant message (fixed, but old history
     *     may still be malformed)
     *   - A mid-turn exception killed the request between pushing the
     *     assistant message and pushing the tool_results user message
     *
     * For any tool_use that has no paired tool_result, inject a synthetic
     * "skipped" tool_result so the conversation replays cleanly.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return array<int, array<string, mixed>>
     */
    private static function patchDanglingToolUses(array $messages): array
    {
        $count = count($messages);
        $result = [];

        for ($i = 0; $i < $count; $i++) {
            $msg = $messages[$i];
            $result[] = $msg;

            if (($msg['role'] ?? '') !== 'assistant' || ! is_array($msg['content'] ?? null)) {
                continue;
            }

            $toolUseIds = [];
            foreach ($msg['content'] as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'tool_use' && ! empty($block['id'])) {
                    $toolUseIds[] = $block['id'];
                }
            }
            if (! $toolUseIds) {
                continue;
            }

            $next = $messages[$i + 1] ?? null;
            $nextIsUser = is_array($next) && ($next['role'] ?? '') === 'user' && is_array($next['content'] ?? null);

            $seenIds = [];
            if ($nextIsUser) {
                foreach ($next['content'] as $block) {
                    if (is_array($block) && ($block['type'] ?? '') === 'tool_result' && ! empty($block['tool_use_id'])) {
                        $seenIds[] = $block['tool_use_id'];
                    }
                }
            }

            $missing = array_values(array_diff($toolUseIds, $seenIds));
            if (! $missing) {
                continue;
            }

            $patches = array_map(fn ($id) => [
                'type' => 'tool_result',
                'tool_use_id' => $id,
                'content' => json_encode(['error' => 'skipped — tool was not paired with a result in the stored conversation']),
                'is_error' => true,
            ], $missing);

            if ($nextIsUser) {
                // Merge patches into the existing next user message when we
                // reach it on the next iteration. Mutate the source array so
                // the next push sees the patched content.
                $messages[$i + 1]['content'] = array_merge($next['content'], $patches);
            } else {
                // No next user message at all — inject one right after this
                // assistant message.
                $result[] = ['role' => 'user', 'content' => $patches];
            }
        }

        return $result;
    }

    /**
     * Log with Laravel Log (Acorn) when available, error_log for errors.
     *
     * Levels: debug (tool calls/results), info (request lifecycle), warning (tool errors), error (exceptions).
     *
     * @param  array<string, mixed>  $context
     */
    private static function log(string $level, string $message, array $context = []): void
    {
        $prefixed = "[gds-assistant] {$message}";

        // Always error_log for warning/error — these should be visible regardless of Acorn
        if (in_array($level, ['warning', 'error'], true)) {
            error_log($prefixed.($context ? ' '.json_encode($context) : ''));
        }

        // Laravel Log for structured logging at all levels. The class_exists
        // check covers "Acorn not booted" — once the facade is in place the
        // static call doesn't throw, so no try/catch is needed.
        if (class_exists(Log::class)) {
            Log::$level($prefixed, $context);
        }
    }

    private function startSSE(): void
    {
        // Release any active PHP session lock so concurrent requests from the
        // same user (e.g. REST calls, admin navigation) aren't blocked while
        // the SSE stream stays open.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        while (ob_get_level()) {
            ob_end_clean();
        }

        set_time_limit(0);

        if (headers_sent()) {
            return;
        }

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('X-Accel-Buffering: no');
    }

    /** @param array<string, mixed> $data */
    private function sendSSE(string $event, array $data): void
    {
        echo "event: {$event}\n";
        echo 'data: '.json_encode($data)."\n\n";

        if (ob_get_level()) {
            ob_flush();
        }
        flush();
    }
}
