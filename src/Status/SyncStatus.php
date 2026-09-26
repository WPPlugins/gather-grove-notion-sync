<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Status;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\Core\Async\DeadLetterLog;
use GatherGrove\NotionSync\Logger;
use GatherGrove\NotionSync\Plugin;

/**
 * Read-only sync-status queries for sibling plugins — chiefly Gather Grove
 * Companion's NotionSync ability pack. No capability checks happen here;
 * callers verify caps. See docs/PUBLIC_API.md for the contract.
 *
 * @gg-cross-plugin-facade — no in-repo caller by design; bin/check-orphans.php
 *   exempts it on this tag.
 */
final class SyncStatus
{
    private const NOTION_BASE_URL = 'https://www.notion.so/';

    /** Log actions that count as a completed sync, as opposed to a failure. */
    private const SYNCED_ACTIONS = ['created', 'updated', 'skipped'];

    /**
     * Sync health for one Elementor form: the last successful sync time, the
     * retry-layer depth, and the most recent error (or null).
     *
     * $form_id is the Elementor form/widget id — a string (stored VARCHAR),
     * not an int. The cross-plugin spec assumed int; the storage is string,
     * so this signature follows the storage.
     *
     * NOTE: since 0.34.4 retries ride the core async JobRunner, whose pending
     * actions and dead-letters are NOT keyed by form. `queue_depth` (pending
     * retries) and `dead` (dead-lettered writes) are therefore reported for the
     * whole notion-sync retry hook, not per-form; `last_sync`/`last_error`
     * remain per-form (read from the activity log). The keys are unchanged for
     * back-compat.
     *
     * @return array{
     *   form_id: string,
     *   last_sync: ?string,
     *   queue_depth: int,
     *   dead: int,
     *   last_error: ?string,
     * }
     */
    public static function for_form(string $form_id): array
    {
        $result = [
            'form_id'     => $form_id,
            'last_sync'   => null,
            'queue_depth' => 0,
            'dead'        => 0,
            'last_error'  => null,
        ];

        if ($form_id === '') {
            return $result;
        }

        global $wpdb;

        if (Logger::tableExists()) {
            $logTable     = $wpdb->prefix . Logger::TABLE;
            $lastSync = $wpdb->get_var($wpdb->prepare(
                'SELECT created_at FROM %i WHERE form_id = %s AND FIND_IN_SET(action, %s) ORDER BY id DESC LIMIT 1',
                $logTable,
                $form_id,
                implode(',', self::SYNCED_ACTIONS)
            ));
            $result['last_sync'] = $lastSync !== null ? (string) $lastSync : null;

            $lastError = $wpdb->get_var($wpdb->prepare(
                "SELECT error FROM %i WHERE form_id = %s AND error IS NOT NULL AND error <> '' ORDER BY id DESC LIMIT 1",
                $logTable,
                $form_id
            ));
            $result['last_error'] = $lastError !== null ? (string) $lastError : null;
        }

        // Retry-layer health (hook-global — see the method docblock). Pending
        // retries live in Action Scheduler; exhausted ones in the core
        // dead-letter log. Both calls degrade to 0 when their backing store is
        // absent (AS not loaded yet / table not created).
        // ⚠ Counted in the database, not by fetching every id and counting the
        // array. `per_page => -1` pulled every pending retry into PHP purely to
        // call count() on it — fine at five, wasteful at five thousand, and
        // this is a public API a sibling plugin polls.
        if (class_exists(\ActionScheduler_Store::class)) {
            $result['queue_depth'] = (int) \ActionScheduler_Store::instance()->query_actions(
                [
                    'hook'   => Plugin::RETRY_HOOK,
                    'status' => \ActionScheduler_Store::STATUS_PENDING,
                ],
                'count'
            );
        } elseif (function_exists('as_get_scheduled_actions')) {
            $pending = as_get_scheduled_actions(
                [
                    'hook'     => Plugin::RETRY_HOOK,
                    'status'   => 'pending',
                    'per_page' => -1,
                ],
                'ids'
            );
            $result['queue_depth'] = is_array($pending) ? count($pending) : 0;
        }

        if (class_exists(DeadLetterLog::class)) {
            $counts         = DeadLetterLog::counts(Plugin::RETRY_HOOK);
            $result['dead'] = (int) ($counts['dead'] ?? 0);
        }

        return $result;
    }

    /**
     * The Notion page URL a given WP submission synced to, or null if it was
     * never synced (or has aged out of the log's rolling window).
     */
    public static function find_synced_entry(int $wp_entry_id): ?string
    {
        if ($wp_entry_id <= 0 || !Logger::tableExists()) {
            return null;
        }

        global $wpdb;
        $logTable = $wpdb->prefix . Logger::TABLE;

        $pageId = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT notion_page_id FROM %i WHERE submission_id = %d AND notion_page_id <> '' ORDER BY id DESC LIMIT 1",
            $logTable,
            $wp_entry_id
        ));

        if ($pageId === '') {
            return null;
        }

        return self::NOTION_BASE_URL . str_replace('-', '', $pageId);
    }
}
