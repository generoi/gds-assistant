<?php

namespace GeneroWP\Assistant\Storage;

use GeneroWP\Assistant\Storage\Records\ConversationRecord;

class ConversationStore
{
    /** Bump when the schema changes so existing installs migrate via dbDelta. */
    private const DB_VERSION = 2;

    private const DB_VERSION_OPTION = 'gds_assistant_conv_db_version';

    public static function tableName(): string
    {
        global $wpdb;

        return $wpdb->prefix.'gds_assistant_conversations';
    }

    public static function createTables(): void
    {
        global $wpdb;

        $table = self::tableName();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE $table (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            uuid char(36) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            title varchar(255) DEFAULT '',
            messages longtext NOT NULL,
            summary text DEFAULT '',
            model varchar(100) NOT NULL DEFAULT '',
            archived tinyint(1) DEFAULT 0,
            total_input_tokens int unsigned DEFAULT 0,
            total_output_tokens int unsigned DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uuid (uuid),
            KEY idx_user_updated (user_id, updated_at),
            KEY idx_user_archived_updated (user_id, archived, updated_at),
            KEY idx_updated_at (updated_at)
        ) $charset;";

        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
    }

    /**
     * Run pending schema migrations on existing installs (cheap version gate).
     */
    public static function maybeUpgrade(): void
    {
        if ((int) get_option(self::DB_VERSION_OPTION, 0) < self::DB_VERSION) {
            self::createTables();
        }
    }

    public function create(int $userId, string $model = ''): string
    {
        global $wpdb;

        $uuid = wp_generate_uuid4();
        $now = current_time('mysql', true);

        $wpdb->insert(self::tableName(), [
            'uuid' => $uuid,
            'user_id' => $userId,
            'title' => '',
            'messages' => '[]',
            'model' => $model,
            'total_input_tokens' => 0,
            'total_output_tokens' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $uuid;
    }

    public function get(string $uuid): ?ConversationRecord
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM '.self::tableName().' WHERE uuid = %s',
                $uuid,
            ),
            ARRAY_A,
        );

        return is_array($row) ? ConversationRecord::fromRow($row) : null;
    }

    /** @param array<string, mixed> $data */
    public function update(string $uuid, array $data): bool
    {
        global $wpdb;

        $update = [];
        if (isset($data['messages'])) {
            $encoded = json_encode($data['messages'], JSON_INVALID_UTF8_SUBSTITUTE);
            if ($encoded === false) {
                error_log('[gds-assistant] Failed to JSON-encode messages for conversation '.$uuid.': '.json_last_error_msg());
            } else {
                $update['messages'] = $encoded;
            }
        }
        if (isset($data['title'])) {
            $update['title'] = $data['title'];
        }
        if (isset($data['total_input_tokens'])) {
            $update['total_input_tokens'] = $data['total_input_tokens'];
        }
        if (isset($data['total_output_tokens'])) {
            $update['total_output_tokens'] = $data['total_output_tokens'];
        }
        if (isset($data['summary'])) {
            $update['summary'] = $data['summary'];
        }
        if (isset($data['archived'])) {
            $update['archived'] = (int) $data['archived'];
        }

        $update['updated_at'] = current_time('mysql', true);

        return (bool) $wpdb->update(
            self::tableName(),
            $update,
            ['uuid' => $uuid],
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function listForUser(int $userId, int $limit = 50, int $offset = 0, ?bool $archived = null): array
    {
        global $wpdb;

        $where = 'WHERE user_id = %d';
        $params = [$userId];

        if ($archived !== null) {
            $where .= ' AND archived = %d';
            $params[] = $archived ? 1 : 0;
        }

        $params[] = $limit;
        $params[] = $offset;

        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT uuid, user_id, title, model, total_input_tokens, total_output_tokens, archived, created_at, updated_at
                FROM '.self::tableName()."
                {$where}
                ORDER BY updated_at DESC
                LIMIT %d OFFSET %d",
                ...$params,
            ),
            ARRAY_A,
        ) ?: [];
    }

    /**
     * List all conversations (admin view).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAll(int $limit = 100, int $offset = 0, ?bool $archived = null): array
    {
        global $wpdb;

        $where = 'WHERE 1=1';
        $params = [];

        if ($archived !== null) {
            $where .= ' AND archived = %d';
            $params[] = $archived ? 1 : 0;
        }

        $params[] = $limit;
        $params[] = $offset;

        return $wpdb->get_results(
            $wpdb->prepare(
                'SELECT uuid, user_id, title, model, total_input_tokens, total_output_tokens, archived, created_at, updated_at
                FROM '.self::tableName()."
                {$where}
                ORDER BY updated_at DESC
                LIMIT %d OFFSET %d",
                ...$params,
            ),
            ARRAY_A,
        ) ?: [];
    }

    public function delete(string $uuid, int $userId): bool
    {
        global $wpdb;

        return (bool) $wpdb->delete(self::tableName(), [
            'uuid' => $uuid,
            'user_id' => $userId,
        ]);
    }

    /**
     * Delete conversations older than $days for all users.
     */
    public function prune(int $days): int
    {
        global $wpdb;

        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));

        return (int) $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM '.self::tableName().' WHERE updated_at < %s',
                $cutoff,
            ),
        );
    }
}
