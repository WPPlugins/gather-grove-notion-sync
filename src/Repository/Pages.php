<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Repository;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\DatabaseRouter;

/**
 * Notion pages this site mirrors, and their rendered content.
 *
 * ## 🔑 The owed sibling payload from bundle-handshakes §2.11
 *
 * Communities has been ready for this since 2026-07-13 and deliberately did not
 * build against a fictional contract: `wp_gg_spaces.notion_page_id` is in its
 * frozen schema and its `wiki_tab` feature key is born-gated, waiting on a seam
 * that did not exist. This is that seam. The handshake records the shape as
 * "settled at the Slice-10 wiki-tab build" — this is the settlement.
 *
 * ## ⚠ This inverts the plugin's data direction
 *
 * Everything else in Notion Sync pushes WordPress data OUT. A wiki tab pulls
 * page content back IN, so this owns its own table, its own refresh cadence and
 * its own failure vocabulary rather than borrowing the submission pipeline's.
 * The two share only the HTTP client and the token.
 *
 * ## The contract, in one paragraph
 *
 * A caller registers a page id with a context saying who wants it and why.
 * Registration is idempotent and additive — two Spaces may reference the same
 * Notion page, and dropping one must not stop syncing for the other.
 * {@see content_for()} returns whatever was last synced, immediately and without
 * a network call, because it is read on a page render. `page_updated` fires only
 * when the content actually changed, so a cache invalidation means something.
 *
 * @since 0.49.0
 */
final class Pages
{
    public const TABLE = 'gg_notion_sync_pages';

    /** A page registered but not yet fetched. */
    public const STATUS_PENDING = 'pending';

    /** Content is current. */
    public const STATUS_SYNCED = 'synced';

    /** Notion says the page is gone or access was revoked. Content is kept. */
    public const STATUS_ORPHANED = 'orphaned';

    /** The last refresh failed for a reason a retry might fix. */
    public const STATUS_FAILED = 'failed';

    private static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . self::TABLE;
    }

    public static function tableExists(): bool
    {
        global $wpdb;
        $table = self::table();

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }

    public static function install(): void
    {
        global $wpdb;
        $table   = self::table();
        $charset = $wpdb->get_charset_collate();

        // `contexts` is JSON rather than a join table: the whole of the query
        // surface is "give me this page" and "which pages need refreshing",
        // neither of which asks a question about a context.
        $sql = "CREATE TABLE {$table} (
            page_id VARCHAR(64) NOT NULL,
            title VARCHAR(255) NOT NULL DEFAULT '',
            html LONGTEXT NULL,
            url VARCHAR(255) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            contexts LONGTEXT NULL,
            content_hash VARCHAR(32) NOT NULL DEFAULT '',
            notion_edited_at DATETIME NULL DEFAULT NULL,
            last_synced_at DATETIME NULL DEFAULT NULL,
            last_error TEXT NULL,
            registered_at DATETIME NOT NULL,
            PRIMARY KEY  (page_id),
            KEY idx_status (status),
            KEY idx_last_synced_at (last_synced_at)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Register a Notion page for syncing. Idempotent and additive.
     *
     * 🔑 Accepts anything `DatabaseRouter::sanitizeId()` accepts, which means a
     * caller can pass the URL straight out of Notion's Copy link button —
     * titled, query-stringed and all — rather than making every sibling plugin
     * re-implement id extraction.
     *
     * @param array<string,mixed> $context Who wants it, e.g.
     *                                     `['source' => 'communities', 'space_id' => 12]`.
     * @return string The canonical page id, or '' if the input was not one.
     */
    public static function register_for_sync(string $page_id, array $context = []): string
    {
        $pageId = DatabaseRouter::sanitizeId($page_id);

        // sanitizeId passes an unrecognisable value through unchanged so it can
        // surface as an API error; here there is no API call to surface it, so
        // a value that is not a Notion id is refused outright.
        if (!self::looksLikeId($pageId)) {
            return '';
        }

        if (!self::tableExists()) {
            self::install();
        }

        global $wpdb;

        $existing = self::row($pageId);
        $contexts = $existing !== null ? self::decodeContexts($existing['contexts'] ?? null) : [];
        $key      = self::contextKey($context);

        if ($key !== '') {
            $contexts[$key] = $context;
        }

        if ($existing === null) {
            $wpdb->insert(
                self::table(),
                [
                    'page_id'       => $pageId,
                    'status'        => self::STATUS_PENDING,
                    'contexts'      => (string) wp_json_encode($contexts),
                    'registered_at' => current_time('mysql', true),
                ],
                ['%s', '%s', '%s', '%s']
            );
        } else {
            $wpdb->update(
                self::table(),
                ['contexts' => (string) wp_json_encode($contexts)],
                ['page_id' => $pageId],
                ['%s'],
                ['%s']
            );
        }

        return $pageId;
    }

    /**
     * Drop one registration. The page keeps syncing while anyone else wants it.
     *
     * ⚠ Returns true when the PAGE was removed, not when the context was — a
     * caller unregistering one of two Spaces gets false, which is the honest
     * answer to "did that stop the sync".
     */
    public static function unregister(string $page_id, array $context = []): bool
    {
        $pageId = DatabaseRouter::sanitizeId($page_id);
        $row    = self::row($pageId);

        if ($row === null) {
            return false;
        }

        $contexts = self::decodeContexts($row['contexts'] ?? null);
        unset($contexts[self::contextKey($context)]);

        global $wpdb;

        if ($contexts === []) {
            $wpdb->delete(self::table(), ['page_id' => $pageId], ['%s']);

            return true;
        }

        $wpdb->update(
            self::table(),
            ['contexts' => (string) wp_json_encode($contexts)],
            ['page_id' => $pageId],
            ['%s'],
            ['%s']
        );

        return false;
    }

    /**
     * The last-synced content for a page, or null if it was never registered.
     *
     * 🚨 Never makes a network call. This is read while rendering a Space page,
     * and a Notion round-trip on a front-end render is how one slow API turns
     * into a slow site. A page that has not synced yet returns with
     * `status => 'pending'` and empty html, which is a state Communities can
     * render honestly.
     *
     * `html` is already escaped ({@see \GatherGrove\NotionSync\Pages\BlockRenderer})
     * and is safe to echo.
     *
     * @return array{page_id:string, title:string, html:string, url:string, status:string, last_synced_at:?string, last_error:?string}|null
     */
    public static function content_for(string $page_id): ?array
    {
        $row = self::row(DatabaseRouter::sanitizeId($page_id));

        if ($row === null) {
            return null;
        }

        return [
            'page_id'        => (string) $row['page_id'],
            'title'          => (string) ($row['title'] ?? ''),
            'html'           => (string) ($row['html'] ?? ''),
            'url'            => (string) ($row['url'] ?? ''),
            'status'         => (string) ($row['status'] ?? self::STATUS_PENDING),
            'last_synced_at' => $row['last_synced_at'] !== null ? (string) $row['last_synced_at'] : null,
            'last_error'     => $row['last_error'] !== null ? (string) $row['last_error'] : null,
        ];
    }

    /** Is the wiki-page seam usable at all? For a sibling's feature gate. */
    public static function is_available(): bool
    {
        return self::tableExists();
    }

    /**
     * Pages due a refresh, oldest first.
     *
     * @return list<string>
     */
    public static function due(int $olderThanSeconds, int $limit = 20): array
    {
        if (!self::tableExists()) {
            return [];
        }

        global $wpdb;

        $cutoff = gmdate('Y-m-d H:i:s', time() - max(0, $olderThanSeconds));

        return array_map('strval', (array) $wpdb->get_col(
            $wpdb->prepare(
                'SELECT page_id FROM %i WHERE status <> %s AND (last_synced_at IS NULL OR last_synced_at < %s) ORDER BY last_synced_at IS NOT NULL, last_synced_at ASC LIMIT %d',
                self::table(),
                self::STATUS_ORPHANED,
                $cutoff,
                $limit
            )
        ));
    }

    /**
     * How many pages are mirrored.
     *
     * ⚠ Exists because the scheduler asks "is anything mirrored?" on every
     * `init`, and answering that with `all()` would run a `SELECT *` over every
     * row — including the LONGTEXT html column — on every request the site
     * serves. Counting is the question actually being asked.
     */
    public static function count(): int
    {
        if (!self::tableExists()) {
            return 0;
        }

        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', self::table()));
    }

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        if (!self::tableExists()) {
            return [];
        }

        global $wpdb;

        return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY registered_at DESC', self::table()), ARRAY_A);
    }

    /**
     * Store a fetched page.
     *
     * 🔑 `page_updated` fires only when the rendered content actually CHANGED.
     * The refresh runs on a cadence whether or not anyone edited the page, so
     * firing every pass would make the hook mean "we looked" rather than
     * "it changed" — and a sibling's cache would be dropped every few minutes
     * for nothing.
     *
     * @param array<string,mixed> $fields
     */
    public static function store(string $pageId, array $fields): void
    {
        global $wpdb;

        $existing = self::row($pageId);
        $html     = (string) ($fields['html'] ?? '');
        $hash     = md5($html);
        $changed  = $existing === null || (string) ($existing['content_hash'] ?? '') !== $hash;

        $wpdb->update(
            self::table(),
            [
                'title'            => mb_substr((string) ($fields['title'] ?? ''), 0, 255),
                'html'             => $html,
                'url'              => mb_substr((string) ($fields['url'] ?? ''), 0, 255),
                'status'           => (string) ($fields['status'] ?? self::STATUS_SYNCED),
                'content_hash'     => $hash,
                'notion_edited_at' => $fields['notion_edited_at'] ?? null,
                'last_synced_at'   => current_time('mysql', true),
                'last_error'       => $fields['last_error'] ?? null,
            ],
            ['page_id' => $pageId],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'],
            ['%s']
        );

        if ($changed) {
            /**
             * A mirrored Notion page's content changed.
             *
             * @param string               $pageId   Canonical Notion page id.
             * @param array<string,mixed>  $contexts Who registered it.
             */
            do_action(
                'gather_grove/notion_sync/page_updated',
                $pageId,
                $existing !== null ? self::decodeContexts($existing['contexts'] ?? null) : []
            );
        }
    }

    /** Record a refresh that failed without losing the content we already have. */
    public static function markFailed(string $pageId, string $status, string $error): void
    {
        global $wpdb;

        $wpdb->update(
            self::table(),
            [
                'status'         => $status,
                'last_error'     => mb_substr($error, 0, 500),
                'last_synced_at' => current_time('mysql', true),
            ],
            ['page_id' => $pageId],
            ['%s', '%s', '%s'],
            ['%s']
        );
    }

    /** @return array<string,mixed>|null */
    private static function row(string $pageId): ?array
    {
        if ($pageId === '' || !self::tableExists()) {
            return null;
        }

        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE page_id = %s', self::table(), $pageId),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string,array<string,mixed>> */
    private static function decodeContexts(mixed $raw): array
    {
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * A stable key for one registration.
     *
     * Two Spaces referencing the same page are two contexts; the same Space
     * re-saved is one. `source` alone is not enough and the whole array is too
     * much (an added key would orphan the old entry).
     *
     * @param array<string,mixed> $context
     */
    private static function contextKey(array $context): string
    {
        $source = (string) ($context['source'] ?? '');
        $id     = (string) ($context['space_id'] ?? ($context['id'] ?? ''));

        if ($source === '') {
            return '';
        }

        return $id === '' ? $source : $source . ':' . $id;
    }

    /** A canonical 8-4-4-4-12 Notion id. */
    private static function looksLikeId(string $candidate): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $candidate) === 1;
    }
}
