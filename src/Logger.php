<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

final class Logger
{
    public const TABLE       = 'gg_notion_sync_log';
    private const MAX_ROWS   = 1000;
    private const ERROR_LIMIT = 1000;

    public static function tableExists(): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        return $found === $table;
    }

    public static function install(): void
    {
        global $wpdb;
        $table   = $wpdb->prefix . self::TABLE;
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            created_at DATETIME NOT NULL,
            form_id VARCHAR(190) NOT NULL DEFAULT '',
            form_name VARCHAR(255) NOT NULL DEFAULT '',
            submission_id BIGINT NULL DEFAULT NULL,
            action VARCHAR(20) NOT NULL DEFAULT '',
            notion_page_id VARCHAR(64) NOT NULL DEFAULT '',
            error TEXT NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'live',
            PRIMARY KEY  (id),
            KEY idx_created_at (created_at),
            KEY idx_action (action),
            KEY idx_form_id (form_id)
        ) {$charset};";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * @param array{
     *   form_id?: string,
     *   form_name?: string,
     *   submission_id?: ?int,
     *   action: string,
     *   notion_page_id?: string,
     *   error?: ?string,
     *   source?: string,
     * } $entry
     */
    public function record(array $entry): void
    {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $row   = [
            'created_at'     => current_time('mysql', true),
            'form_id'        => mb_substr((string) ($entry['form_id'] ?? ''), 0, 190),
            'form_name'      => mb_substr((string) ($entry['form_name'] ?? ''), 0, 255),
            'submission_id'  => isset($entry['submission_id']) && $entry['submission_id'] !== null ? (int) $entry['submission_id'] : null,
            'action'         => mb_substr((string) ($entry['action'] ?? ''), 0, 20),
            'notion_page_id' => mb_substr((string) ($entry['notion_page_id'] ?? ''), 0, 64),
            'error'          => isset($entry['error']) && $entry['error'] !== null ? mb_substr((string) $entry['error'], 0, self::ERROR_LIMIT) : null,
            'source'         => mb_substr((string) ($entry['source'] ?? 'live'), 0, 20),
        ];
        $inserted = $wpdb->insert($table, $row);
        if ($inserted === false && !self::tableExists()) {
            self::install();
            $wpdb->insert($table, $row);
        }
        $this->maybePrune();
    }

    /**
     * Trim the log, occasionally rather than always.
     *
     * ⚠ The cap is soft by design — nothing reads more than the newest 50 rows,
     * and the table exists to be capped, not to be exact. Pruning on every write
     * cost two extra queries per synced submission (a lookup and, once the table
     * had reached the cap — which is the steady state — a DELETE as well), so
     * every backfill chunk paid 75 queries to keep a 1 000-row table at 1 000
     * rows. At one write in fifty the table hovers a little above the cap and
     * the cost is 1/50th.
     */
    private function maybePrune(): void
    {
        try {
            $roll = random_int(1, 50);
        } catch (\Exception) {
            $roll = 1;
        }

        if ($roll !== 1) {
            return;
        }

        $this->prune();
    }

    private function prune(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $cutoffId = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i ORDER BY id DESC LIMIT 1 OFFSET %d',
            $table,
            self::MAX_ROWS - 1
        ));
        if ($cutoffId > 0) {
            $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id < %d', $table, $cutoffId));
        }
    }

    /**
     * @return list<object>
     */
    public function recent(int $limit = 50): array
    {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i ORDER BY id DESC LIMIT %d',
            $table,
            max(1, $limit)
        ));
        return is_array($rows) ? $rows : [];
    }

    public function count(): int
    {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
    }

    /**
     * @return array<string, int>  e.g. ['created' => 12, 'updated' => 3, 'failed' => 1]
     */
    public function actionCounts(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT action, COUNT(*) AS c FROM %i GROUP BY action', $table), ARRAY_A);
        $out = [];
        foreach ((array) $rows as $row) {
            $out[(string) $row['action']] = (int) $row['c'];
        }
        return $out;
    }

    /**
     * Per-source sync counts + most-recent timestamp, for the Sources tab.
     * Counts only successful writes (created/updated/skipped), not failures.
     *
     * @return array<string, array{count:int, last:?string}>  source => stats
     */
    public function sourceStats(): array
    {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT source, COUNT(*) AS c, MAX(created_at) AS last FROM %i WHERE action IN ('created','updated','skipped') GROUP BY source",
                $table
            ),
            ARRAY_A
        );
        $out = [];
        foreach ((array) $rows as $row) {
            $out[(string) $row['source']] = [
                'count' => (int) $row['c'],
                'last'  => $row['last'] !== null ? (string) $row['last'] : null,
            ];
        }
        return $out;
    }

    public function clear(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . self::TABLE;
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $table));
    }
}
