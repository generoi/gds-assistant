<?php

namespace GeneroWP\Assistant\Bridge;

use GeneroWP\Assistant\Cron\SkillScheduler;

class SkillsToolProvider implements ToolProviderInterface
{
    private const PREFIX = 'assistant__skills-';

    public function getTools(): array
    {
        return [
            [
                'name' => 'assistant__skills-list',
                'description' => 'List all available AI assistant skills (reusable prompt templates).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => (object) [],
                ],
            ],
            [
                'name' => 'assistant__skills-create',
                'description' => 'Create a new AI assistant skill (reusable prompt template). The skill becomes available to all users via /slug in the chat.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => 'Skill name (e.g. "Translate Product Page")'],
                        'slug' => ['type' => 'string', 'description' => 'Short slash-command slug (e.g. "translate-product")'],
                        'description' => ['type' => 'string', 'description' => 'Brief description of what the skill does'],
                        'prompt' => ['type' => 'string', 'description' => 'The full prompt template. Can include {{placeholders}} that the user fills in.'],
                        'model' => ['type' => 'string', 'description' => 'Preferred model key (e.g. "gemini:gemini-flash", "anthropic:sonnet"). Auto-switches when skill is invoked. Leave empty for user\'s current selection.'],
                        'schedule' => ['type' => 'string', 'description' => 'Auto-run schedule: "hourly", "daily", "weekly", or empty to disable.', 'enum' => ['', 'hourly', 'daily', 'weekly']],
                    ],
                    'required' => ['title', 'prompt'],
                ],
            ],
            [
                'name' => 'assistant__skills-update',
                'description' => 'Update an existing AI assistant skill by ID.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'integer', 'description' => 'Skill post ID'],
                        'title' => ['type' => 'string'],
                        'slug' => ['type' => 'string'],
                        'description' => ['type' => 'string'],
                        'prompt' => ['type' => 'string'],
                        'model' => ['type' => 'string', 'description' => 'Preferred model key'],
                        'schedule' => ['type' => 'string', 'description' => 'Auto-run schedule: "hourly", "daily", "weekly", or empty to disable.', 'enum' => ['', 'hourly', 'daily', 'weekly']],
                    ],
                    'required' => ['id'],
                ],
            ],
        ];
    }

    public function executeTool(string $name, array $input): mixed
    {
        // Verify user has permission to manage skills
        $capability = apply_filters('gds-assistant/capability', 'edit_posts');
        if (! current_user_can($capability)) {
            return new \WP_Error('forbidden', 'Insufficient permissions');
        }

        return match ($name) {
            'assistant__skills-list' => $this->listSkills(),
            'assistant__skills-create' => $this->createSkill($input),
            'assistant__skills-update' => $this->updateSkill($input),
            default => new \WP_Error('unknown_skill_tool', "Unknown tool: {$name}"),
        };
    }

    public function handles(string $name): bool
    {
        return str_starts_with($name, self::PREFIX);
    }

    /** @return array<int, array<string, mixed>> */
    private function listSkills(): array
    {
        $posts = get_posts([
            'post_type' => 'assistant_skill',
            'post_status' => 'any',
            'numberposts' => 100,
            'orderby' => 'title',
            'order' => 'ASC',
        ]);

        return array_map(fn ($post) => [
            'id' => $post->ID,
            'slug' => $post->post_name,
            'title' => $post->post_title,
            'description' => $post->post_excerpt,
            'prompt' => $post->post_content,
            'status' => $post->post_status,
        ], $posts);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|\WP_Error
     */
    private function createSkill(array $input): array|\WP_Error
    {
        $title = sanitize_text_field((string) ($input['title'] ?? ''));
        $prompt = wp_kses_post((string) ($input['prompt'] ?? ''));
        $slug = isset($input['slug']) ? sanitize_title((string) $input['slug']) : '';
        $description = isset($input['description']) ? sanitize_textarea_field((string) $input['description']) : '';

        if (! $title || ! $prompt) {
            return new \WP_Error('invalid_input', 'Title and prompt are required');
        }
        if (mb_strlen($title) > 200) {
            return new \WP_Error('invalid_input', 'Title too long (max 200 characters)');
        }
        if (mb_strlen($prompt) > 50000) {
            return new \WP_Error('invalid_input', 'Prompt too long (max 50000 characters)');
        }

        $schedule = '';
        if (isset($input['schedule']) && (string) $input['schedule'] !== '') {
            if (! current_user_can('manage_options')) {
                return new \WP_Error('forbidden', 'Only administrators can schedule skills.');
            }
            $schedule = in_array($input['schedule'], ['hourly', 'daily', 'weekly'], true) ? $input['schedule'] : '';
        }

        $postId = wp_insert_post([
            'post_type' => 'assistant_skill',
            'post_title' => $title,
            'post_name' => $slug,
            'post_content' => $prompt,
            'post_excerpt' => $description,
            'post_status' => 'publish',
        ], true);

        if (is_wp_error($postId)) {
            return $postId;
        }

        if (! empty($input['model'])) {
            update_post_meta($postId, '_assistant_model', sanitize_text_field((string) $input['model']));
        }

        if ($schedule !== '') {
            $post = get_post($postId);
            update_post_meta($postId, '_assistant_schedule', $schedule);
            if ($post) {
                update_post_meta($postId, SkillScheduler::SCHEDULE_HASH_META, SkillScheduler::computeContentHash($post->post_content));
            }
        }

        $post = get_post($postId);

        return [
            'id' => $post->ID,
            'slug' => $post->post_name,
            'title' => $post->post_title,
            'description' => $post->post_excerpt,
            'model' => get_post_meta($postId, '_assistant_model', true) ?: '',
            'message' => "Skill created. Users can invoke it with /{$post->post_name} in the chat.",
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|\WP_Error
     */
    private function updateSkill(array $input): array|\WP_Error
    {
        $id = (int) ($input['id'] ?? 0);
        $post = get_post($id);

        if (! $post || $post->post_type !== 'assistant_skill') {
            return new \WP_Error('not_found', 'Skill not found');
        }

        if (! current_user_can('edit_post', $id)) {
            return new \WP_Error('forbidden', 'You do not have permission to edit this skill.');
        }

        $existingSchedule = (string) get_post_meta($id, '_assistant_schedule', true);
        if ($existingSchedule !== '' && ! current_user_can('manage_options')) {
            return new \WP_Error('forbidden', 'Only administrators can edit scheduled skills.');
        }

        if (isset($input['schedule']) && ! current_user_can('manage_options')) {
            $requestedSchedule = (string) $input['schedule'];
            if ($requestedSchedule !== '' && $requestedSchedule !== $existingSchedule) {
                return new \WP_Error('forbidden', 'Only administrators can schedule skills.');
            }
        }

        $update = ['ID' => $id];
        if (isset($input['title'])) {
            $title = sanitize_text_field((string) $input['title']);
            if ($title === '' || mb_strlen($title) > 200) {
                return new \WP_Error('invalid_input', 'Title must be between 1 and 200 characters');
            }
            $update['post_title'] = $title;
        }
        if (isset($input['slug'])) {
            $update['post_name'] = sanitize_title((string) $input['slug']);
        }
        if (isset($input['prompt'])) {
            $prompt = wp_kses_post((string) $input['prompt']);
            if ($prompt === '' || mb_strlen($prompt) > 50000) {
                return new \WP_Error('invalid_input', 'Prompt must be between 1 and 50000 characters');
            }
            $update['post_content'] = $prompt;
        }
        if (isset($input['description'])) {
            $update['post_excerpt'] = sanitize_textarea_field((string) $input['description']);
        }

        $result = wp_update_post($update, true);
        if (is_wp_error($result)) {
            return $result;
        }

        if (isset($input['model'])) {
            update_post_meta($id, '_assistant_model', sanitize_text_field((string) $input['model']));
        }

        $post = get_post($id);

        if (isset($input['schedule']) && current_user_can('manage_options')) {
            $schedule = in_array($input['schedule'], ['hourly', 'daily', 'weekly'], true) ? $input['schedule'] : '';
            update_post_meta($id, '_assistant_schedule', $schedule);
            if ($schedule !== '' && $post) {
                update_post_meta($id, SkillScheduler::SCHEDULE_HASH_META, SkillScheduler::computeContentHash($post->post_content));
            } else {
                delete_post_meta($id, SkillScheduler::SCHEDULE_HASH_META);
            }
        } elseif ($existingSchedule !== '' && current_user_can('manage_options') && $post) {
            update_post_meta($id, SkillScheduler::SCHEDULE_HASH_META, SkillScheduler::computeContentHash($post->post_content));
        }

        return [
            'id' => $post->ID,
            'slug' => $post->post_name,
            'title' => $post->post_title,
            'description' => $post->post_excerpt,
            'message' => 'Skill updated.',
        ];
    }
}
