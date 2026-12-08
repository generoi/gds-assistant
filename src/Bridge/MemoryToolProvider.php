<?php

namespace GeneroWP\Assistant\Bridge;

class MemoryToolProvider implements ToolProviderInterface
{
    private const PREFIX = 'assistant__memory-';

    public function getTools(): array
    {
        return [
            [
                'name' => 'assistant__memory-list',
                'description' => 'List all saved memory entries (persistent facts about this site learned from previous conversations).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'assistant__memory-save',
                'description' => 'Save a useful fact about this site to memory. Will persist across all future conversations. Use when you discover something worth remembering (site structure, preferences, key IDs, common patterns, user preferences).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Short title (e.g. "Default contact email", "Site languages")'],
                        'content' => ['type' => 'string', 'description' => 'The fact to remember (e.g. "Contact forms send to oskar@genero.fi", "Site has 3 languages: fi (default), en, sv")'],
                    ],
                    'required' => ['title', 'content'],
                ],
            ],
            [
                'name' => 'assistant__memory-forget',
                'description' => 'Delete a memory entry by ID (if it is outdated or incorrect).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Memory entry post ID to delete'],
                    ],
                    'required' => ['id'],
                ],
            ],
        ];
    }

    public function executeTool(string $name, array $input): mixed
    {
        $capability = apply_filters('gds-assistant/capability', 'edit_posts');
        if (! current_user_can($capability)) {
            return new \WP_Error('forbidden', 'Insufficient permissions');
        }

        return match ($name) {
            'assistant__memory-list' => $this->listMemories(),
            'assistant__memory-save' => $this->saveMemory($input),
            'assistant__memory-forget' => $this->forgetMemory($input),
            default => new \WP_Error('unknown_tool', "Unknown tool: {$name}"),
        };
    }

    public function handles(string $name): bool
    {
        return str_starts_with($name, self::PREFIX);
    }

    /** @return array<int, array<string, mixed>> */
    private function listMemories(): array
    {
        $posts = get_posts([
            'post_type' => 'assistant_memory',
            'post_status' => 'publish',
            'numberposts' => 100,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        return array_map(fn ($p) => [
            'id' => $p->ID,
            'title' => $p->post_title,
            'content' => $p->post_content,
            'source' => get_post_meta($p->ID, '_memory_source', true) ?: 'manual',
            'date' => $p->post_date,
        ], $posts);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|\WP_Error
     */
    private function saveMemory(array $input): array|\WP_Error
    {
        $title = sanitize_text_field($input['title'] ?? '');
        $content = sanitize_textarea_field($input['content'] ?? '');
        if (! $title || ! $content) {
            return new \WP_Error('invalid_input', 'Title and content are required');
        }
        if (mb_strlen($title) > 200 || mb_strlen($content) > 5000) {
            return new \WP_Error('invalid_input', 'Title max 200 chars, content max 5000 chars');
        }

        // Cap the total number of entries. Memory is injected into every
        // future system prompt, so an unbounded store is both a cost/context
        // sink and a larger prompt-injection surface. Matches the load limit
        // in SystemPrompt::getMemoryEntries().
        $max = (int) apply_filters('gds-assistant/max_memory_entries', 50);
        $published = (int) (wp_count_posts('assistant_memory')->publish ?? 0);
        if ($published >= $max) {
            return new \WP_Error(
                'memory_full',
                sprintf('Memory is full (%d/%d entries). Delete an outdated entry with assistant__memory-forget before saving a new one.', $published, $max),
            );
        }

        $postId = wp_insert_post([
            'post_type' => 'assistant_memory',
            'post_title' => $title,
            'post_content' => $content,
            'post_status' => 'publish',
        ], true);

        if (is_wp_error($postId)) {
            return $postId;
        }

        update_post_meta($postId, '_memory_source', 'auto');

        return [
            'id' => $postId,
            'title' => $input['title'] ?? '',
            'message' => 'Memory saved. This will be available in all future conversations.',
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|\WP_Error
     */
    private function forgetMemory(array $input): array|\WP_Error
    {
        $id = (int) ($input['id'] ?? 0);
        $post = get_post($id);

        if (! $post || $post->post_type !== 'assistant_memory') {
            return new \WP_Error('not_found', 'Memory entry not found');
        }

        if (! current_user_can('delete_post', $id)) {
            return new \WP_Error('forbidden', 'You do not have permission to delete this memory entry.');
        }

        wp_delete_post($id, true);

        return ['deleted' => true, 'id' => $id];
    }
}
