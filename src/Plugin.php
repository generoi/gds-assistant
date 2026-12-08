<?php

namespace GeneroWP\Assistant;

class Plugin
{
    private const SKILLS_CACHE_TRANSIENT = 'gds_assistant_published_skills';

    protected static ?self $instance = null;

    public readonly string $file;

    public readonly string $path;

    public readonly string $url;

    /**
     * Get an environment variable with fallback to wp-config.php constants.
     */
    public static function env(string $key, mixed $default = null): mixed
    {
        if (function_exists('env')) {
            return env($key, $default);
        }

        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        if (defined($key)) {
            return constant($key);
        }

        return $default;
    }

    public static function getInstance(): self
    {
        if (! isset(self::$instance)) {
            self::$instance = new self;
        }

        return self::$instance;
    }

    public function __construct()
    {
        $this->file = realpath(__DIR__.'/../gds-assistant.php');
        $this->path = untrailingslashit(plugin_dir_path($this->file));
        $this->url = untrailingslashit(plugin_dir_url($this->file));

        add_action('init', [$this, 'registerPostTypes']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets']);
        add_action('rest_api_init', [$this, 'registerRestRoutes']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueueBlockEditorAssets']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueueSkillEditorAssets']);
        add_action('gds-assistant/register_tools', [$this, 'registerToolProviders']);

        // Force human approval for irreversible writes (form field structure,
        // taxonomy terms) that aren't flagged destructive and would otherwise
        // execute silently. See Bridge\DestructiveGuard.
        add_filter('gds-assistant/tool_requires_approval', [Bridge\DestructiveGuard::class, 'requiresApproval'], 10, 3);

        add_action('gds_assistant_cleanup', [$this, 'runCleanup']);
        add_action('gds_assistant_run_scheduled_skills', [Cron\SkillScheduler::class, 'run']);

        add_action('rest_insert_attachment', [$this, 'tagAssistantUpload']);

        // Guard scheduled skills against non-admin content edits and bust
        // published skills cache whenever a skill changes.
        add_action('save_post_assistant_skill', [$this, 'guardAndBustSkill'], 10, 2);
        add_action('updated_post_meta', [$this, 'onSkillMetaChanged'], 10, 4);
        add_action('added_post_meta', [$this, 'onSkillMetaChanged'], 10, 4);
        add_action('deleted_post_meta', [$this, 'onSkillMetaChanged'], 10, 4);
        add_action('trashed_post', [$this, 'maybeBustSkillsCache']);
        add_action('untrashed_post', [$this, 'maybeBustSkillsCache']);

        // Bust system prompt cache when relevant data changes
        add_action('update_option_gds_assistant_custom_prompt', [Llm\SystemPrompt::class, 'bustCache']);
        add_action('update_option_gds_assistant_auto_memory', [Llm\SystemPrompt::class, 'bustCache']);
        add_action('save_post_assistant_memory', [Llm\SystemPrompt::class, 'bustCache']);
        add_action('delete_post', function (int $postId) {
            $postType = get_post_type($postId);
            if ($postType === 'assistant_memory') {
                Llm\SystemPrompt::bustCache();
            } elseif ($postType === 'assistant_skill') {
                self::bustSkillsCache();
            }
        });

        // Settings page
        new Admin\SettingsPage($this);

        // CLI — only active when WP-CLI is loaded.
        Cli\AuditCommand::register();

        register_activation_hook($this->file, [$this, 'activate']);
        register_deactivation_hook($this->file, [$this, 'deactivate']);
    }

    public function enqueueAdminAssets(): void
    {
        $capability = apply_filters('gds-assistant/capability', 'edit_posts');
        if (! current_user_can($capability)) {
            return;
        }

        if (! Llm\AiSupport::isEnabled()) {
            return;
        }

        // Don't load widget if no AI provider is configured
        if (! Llm\ProviderRegistry::hasAnyProvider()) {
            return;
        }

        $assetFile = $this->path.'/build/admin-chat.asset.php';
        if (! file_exists($assetFile)) {
            return;
        }

        $asset = require $assetFile;

        wp_enqueue_script(
            'gds-assistant',
            $this->url.'/build/admin-chat.js',
            $asset['dependencies'],
            $asset['version'],
            true,
        );

        wp_enqueue_style(
            'gds-assistant',
            $this->url.'/build/admin-chat.css',
            [],
            $asset['version'],
        );

        $modelConfig = Llm\ProviderRegistry::getModelsForFrontend();
        $defaultMaxTokens = (int) (self::env('GDS_ASSISTANT_MAX_TOKENS') ?: 4096);

        wp_localize_script('gds-assistant', 'gdsAssistant', [
            'restUrl' => rest_url('gds-assistant/v1/'),
            'restBase' => rest_url('wp/v2/'),
            'nonce' => wp_create_nonce('wp_rest'),
            'models' => $modelConfig,
            'modelPricing' => $modelConfig['pricing'],
            'defaultMaxTokens' => $defaultMaxTokens,
            'skills' => $this->getPublishedSkills(),
            'voiceLanguages' => $this->voiceLanguages(),
        ]);
    }

    /**
     * Languages offered in the voice-input picker, as BCP-47 codes the Web
     * Speech API understands. Sourced from Polylang when present (soft
     * dependency); empty otherwise, in which case the picker is hidden and
     * dictation just uses the page/browser language.
     *
     * @return array<int, array{code: string, name: string, slug: string}>
     */
    private function voiceLanguages(): array
    {
        if (! function_exists('PLL') || ! PLL() || ! isset(PLL()->model)) {
            return [];
        }

        try {
            $languages = PLL()->model->get_languages_list();
        } catch (\Throwable $e) {
            // Polylang's languages-list lookup can throw if its model isn't
            // fully bootstrapped (rare race during plugin activation). Log
            // instead of swallowing so a real misconfiguration surfaces in
            // debug.log rather than degrading silently.
            error_log('[gds-assistant] Polylang voice-language lookup failed: '.$e->getMessage());

            return [];
        }

        if (! is_array($languages) || count($languages) < 2) {
            return [];
        }

        return array_values(array_map(fn ($lang) => [
            // ->w3c is Polylang's BCP-47 tag (e.g. "sv-SE", "fi", "en-US").
            'code' => $lang->w3c ?: str_replace('_', '-', (string) $lang->locale),
            'name' => (string) $lang->name,
            'slug' => (string) $lang->slug,
        ], $languages));
    }

    public function registerRestRoutes(): void
    {
        $chatEndpoint = new Api\ChatEndpoint;
        $chatEndpoint->register();

        $conversationEndpoint = new Api\ConversationEndpoint;
        $conversationEndpoint->register();

        $mcpAuthEndpoint = new Api\McpAuthEndpoint;
        $mcpAuthEndpoint->register();

        $undoEndpoint = new Api\UndoEndpoint;
        $undoEndpoint->register();

        (new Api\BlockMarkupEndpoint)->register();
    }

    public function registerPostTypes(): void
    {
        register_post_type('assistant_skill', [
            'labels' => [
                'name' => 'Skills',
                'singular_name' => 'Skill',
                'add_new_item' => 'Add New Skill',
                'edit_item' => 'Edit Skill',
                'menu_name' => 'AI Skills',
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => false, // Managed via AI Assistant > Skills DataView
            'show_in_rest' => true,
            'rest_base' => 'assistant-skills',
            'supports' => ['title', 'editor', 'excerpt', 'revisions', 'author'],
            'capability_type' => 'post',
            'map_meta_cap' => true,
            'has_archive' => false,
            'rewrite' => false,
        ]);

        register_post_meta('assistant_skill', '_assistant_model', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
        ]);
        register_post_meta('assistant_skill', '_assistant_schedule', [
            'show_in_rest' => true,
            'single' => true,
            'type' => 'string',
            'default' => '',
            // Scheduled skills run unattended with the author's privileges, so
            // only administrators may set a schedule. SkillScheduler also
            // re-checks the author's capability at run time.
            'auth_callback' => fn () => current_user_can('manage_options'),
        ]);

        register_post_type('assistant_memory', [
            'labels' => [
                'name' => 'Memory',
                'singular_name' => 'Memory Entry',
                'add_new_item' => 'Add Memory',
                'edit_item' => 'Edit Memory',
                'menu_name' => 'AI Memory',
            ],
            'public' => false,
            'show_ui' => true,
            'show_in_menu' => false, // Managed via settings page DataView
            'show_in_rest' => true,
            'rest_base' => 'assistant-memory',
            'supports' => ['title', 'editor', 'revisions'],
            // Memory entries are injected into the site-wide system prompt for
            // every conversation, so restrict REST/CPT mutations to admins.
            'capabilities' => [
                'edit_post' => 'manage_options',
                'read_post' => 'edit_posts',
                'delete_post' => 'manage_options',
                'edit_posts' => 'manage_options',
                'edit_others_posts' => 'manage_options',
                'publish_posts' => 'manage_options',
                'read_private_posts' => 'manage_options',
                'create_posts' => 'manage_options',
            ],
            'map_meta_cap' => false,
            'has_archive' => false,
            'rewrite' => false,
        ]);

        // Install bundled default skills on first load after upgrade. Runs
        // in init (not activation) because activation hooks don't fire
        // when updating via Composer — and the version gate makes it cheap.
        Bridge\DefaultSkills::maybeInstall();

        // Migrate storage schemas on Composer upgrades where activation hooks
        // don't fire. Version-gated so it's a single option read on steady state.
        Storage\ConversationStore::maybeUpgrade();
        Storage\AuditLog::maybeUpgrade();
    }

    public function tagAssistantUpload(\WP_Post $attachment): void
    {
        if (! empty($_GET['gds_assistant'])) {
            update_post_meta($attachment->ID, '_gds_assistant_upload', '1');
        }
    }

    /**
     * Enqueue Gutenberg-only integrations (block toolbar actions & write-at-cursor)
     * exclusively inside the block editor so non-editor admin pages never pull in
     * wp-block-editor / wp-editor bundles.
     */
    public function enqueueBlockEditorAssets(): void
    {
        $capability = apply_filters('gds-assistant/capability', 'edit_posts');
        if (! current_user_can($capability)) {
            return;
        }

        if (! Llm\AiSupport::isEnabled() || ! Llm\ProviderRegistry::hasAnyProvider()) {
            return;
        }

        $assetFile = $this->path.'/build/editor-integration.asset.php';
        if (! file_exists($assetFile)) {
            return;
        }

        $asset = require $assetFile;
        wp_enqueue_script(
            'gds-assistant-editor-integration',
            $this->url.'/build/editor-integration.js',
            $asset['dependencies'],
            $asset['version'],
            true,
        );
    }

    public function enqueueSkillEditorAssets(): void
    {
        $screen = get_current_screen();
        if (! $screen || $screen->post_type !== 'assistant_skill') {
            return;
        }

        $assetFile = $this->path.'/build/skill-editor.asset.php';
        if (! file_exists($assetFile)) {
            return;
        }

        $asset = require $assetFile;
        wp_enqueue_script(
            'gds-assistant-skill-editor',
            $this->url.'/build/skill-editor.js',
            $asset['dependencies'],
            $asset['version'],
            true,
        );

        // Pass model options to JS
        $modelConfig = Llm\ProviderRegistry::getModelsForFrontend();
        wp_localize_script('gds-assistant-skill-editor', 'gdsAssistantSkill', [
            'models' => $modelConfig['providers'],
        ]);
    }

    public function registerToolProviders(Bridge\ToolRegistry $registry): void
    {
        // Register WP Abilities API tools (from gds-mcp and other ability providers)
        if (function_exists('wp_get_abilities')) {
            $registry->register(new Bridge\AbilitiesToolProvider);
        }

        // Skills CRUD tools (always available)
        $registry->register(new Bridge\SkillsToolProvider);

        // Memory tools (persistent knowledge base)
        $registry->register(new Bridge\MemoryToolProvider);

        // Undo tools (restore a previous change from the audit-log snapshot)
        $registry->register(new Bridge\UndoToolProvider);

        // Image generation via OpenAI gpt-image-1 → WP media library. Only
        // registers when an OpenAI key is configured; the model would just
        // see a phantom tool otherwise.
        if (Llm\ProviderRegistry::getApiKey('openai')) {
            $registry->register(new Bridge\ImageGenerationToolProvider);
        }

        // Remote MCP server tools (Asana, Figma, etc.) — only registers if
        // gds-assistant/mcp_servers or GDS_ASSISTANT_MCP_SERVERS is set.
        if (! empty(Mcp\ServerRegistry::all())) {
            $registry->register(new Bridge\McpToolProvider);
        }
    }

    /**
     * Security guard on `save_post_assistant_skill`:
     *  - If a non-admin saves a skill, strip any `_assistant_schedule` and hash
     *    so Editors/Authors cannot tamper with an already-scheduled Admin skill.
     *  - If an admin saves a scheduled skill, record the SHA-256 content hash
     *    that SkillScheduler verifies before executing unattended.
     *  - Bust the published skills transient cache.
     */
    public function guardAndBustSkill(int $postId, \WP_Post $post): void
    {
        if (wp_is_post_autosave($postId) || wp_is_post_revision($postId)) {
            return;
        }

        self::bustSkillsCache();

        if (! current_user_can('manage_options')) {
            delete_post_meta($postId, '_assistant_schedule');
            delete_post_meta($postId, Cron\SkillScheduler::SCHEDULE_HASH_META);

            return;
        }

        $schedule = (string) get_post_meta($postId, '_assistant_schedule', true);
        if ($schedule !== '') {
            update_post_meta(
                $postId,
                Cron\SkillScheduler::SCHEDULE_HASH_META,
                Cron\SkillScheduler::computeContentHash($post->post_content),
            );
        } else {
            delete_post_meta($postId, Cron\SkillScheduler::SCHEDULE_HASH_META);
        }
    }

    /**
     * Keep `_assistant_schedule_hash` in sync when `_assistant_schedule` is
     * modified via REST/meta APIs (which run after `save_post`), and bust the
     * published skills cache when `_assistant_model` changes.
     */
    public function onSkillMetaChanged(mixed $metaId, int $postId, string $metaKey, mixed $metaValue): void
    {
        if (get_post_type($postId) !== 'assistant_skill') {
            return;
        }

        if ($metaKey === '_assistant_model') {
            self::bustSkillsCache();

            return;
        }

        if ($metaKey !== '_assistant_schedule') {
            return;
        }

        if (! current_user_can('manage_options')) {
            if ($metaValue !== '') {
                delete_post_meta($postId, '_assistant_schedule');
            }
            delete_post_meta($postId, Cron\SkillScheduler::SCHEDULE_HASH_META);

            return;
        }

        $schedule = (string) get_post_meta($postId, '_assistant_schedule', true);
        if ($schedule !== '') {
            $post = get_post($postId);
            if ($post) {
                update_post_meta(
                    $postId,
                    Cron\SkillScheduler::SCHEDULE_HASH_META,
                    Cron\SkillScheduler::computeContentHash($post->post_content),
                );
            }
        } else {
            delete_post_meta($postId, Cron\SkillScheduler::SCHEDULE_HASH_META);
        }
    }

    public function maybeBustSkillsCache(int $postId): void
    {
        if (get_post_type($postId) === 'assistant_skill') {
            self::bustSkillsCache();
        }
    }

    public static function bustSkillsCache(): void
    {
        delete_transient(self::SKILLS_CACHE_TRANSIENT);
    }

    /** @return array<int, array<string, mixed>> */
    private function getPublishedSkills(): array
    {
        $cached = get_transient(self::SKILLS_CACHE_TRANSIENT);
        if (is_array($cached)) {
            return $cached;
        }

        $posts = get_posts([
            'post_type' => 'assistant_skill',
            'post_status' => 'publish',
            'numberposts' => 100,
            'orderby' => 'title',
            'order' => 'ASC',
        ]);

        $skills = array_map(fn ($post) => [
            'id' => $post->ID,
            'slug' => $post->post_name,
            'title' => $post->post_title,
            'description' => $post->post_excerpt,
            'prompt' => $post->post_content,
            'model' => get_post_meta($post->ID, '_assistant_model', true) ?: '',
        ], $posts);

        set_transient(self::SKILLS_CACHE_TRANSIENT, $skills, HOUR_IN_SECONDS);

        return $skills;
    }

    public function runCleanup(): void
    {
        $days = apply_filters('gds-assistant/retention_days', 30);

        (new Storage\ConversationStore)->prune($days);
        (new Storage\AuditLog)->prune($days);
    }

    public function activate(): void
    {
        Storage\ConversationStore::createTables();
        Storage\AuditLog::createTables();
        Bridge\DefaultSkills::maybeInstall();

        if (! wp_next_scheduled('gds_assistant_cleanup')) {
            wp_schedule_event(time(), 'daily', 'gds_assistant_cleanup');
        }
        if (! wp_next_scheduled('gds_assistant_run_scheduled_skills')) {
            wp_schedule_event(time(), 'hourly', 'gds_assistant_run_scheduled_skills');
        }
    }

    public function deactivate(): void
    {
        wp_clear_scheduled_hook('gds_assistant_cleanup');
        wp_clear_scheduled_hook('gds_assistant_run_scheduled_skills');
    }
}
