<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which submissions the backfill has already pushed to Notion.
 *
 * ## 🔑 Why this is a table and not the option it used to be
 *
 * It was one `wp_options` row holding `submission_id => timestamp`, FIFO-capped
 * at 50 000 entries. At the cap that row serialises to roughly a megabyte and
 * inflates to three or four in PHP. Every chunk of 25 rows paid a 1 MB read and
 * `unserialize` of 50 000 elements; after the 0.43.0 fix that made the backfill
 * record progress per row rather than per chunk — which it had to, or an
 * interrupted chunk re-pushed everything it had already synced — it paid a 1 MB
 * WRITE per row as well. A 100 000-row backfill would have written something
 * like four gigabytes of option data to remember 100 000 integers.
 *
 * A table with the id as the primary key makes every one of those operations
 * what it always should have been: an indexed insert, an indexed lookup, and a
 * `COUNT(*)`. The admin's "already synced" number stops reading a megabyte to
 * print one integer.
 *
 * ⚠ It also retires the FIFO cap, which was a correctness problem of its own:
 * past 50 000 the OLDEST ids were dropped, so those submissions read as
 * unsynced again and a later pass pushed them to Notion a second time. A row
 * per submission has no such horizon.
 *
 * @since 0.44.0
 */
final class SyncedSubmissions
{
    public const TABLE = 'gg_notion_sync_synced';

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

        // submission_id is the primary key, so a re-push is an idempotent
        // INSERT IGNORE rather than a read-modify-write.
        $sql = "CREATE TABLE {$table} (
            submission_id BIGINT UNSIGNED NOT NULL,
            synced_at DATETIME NOT NULL,
            PRIMARY KEY  (submission_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * The Elementor submission the live path is handling right now: the newest
     * row saved for this form in the last two minutes that is not yet marked.
     *
     * 🔑 Elementor Pro runs its "Collect Submissions" action BEFORE it fires
     * `elementor_pro/forms/new_record`, so by the time the live handler runs
     * the row exists — but Elementor keeps its id private. Looking it up here
     * is what lets a submission pushed live be marked, so a later backfill
     * does not push it to Notion a second time (audit 2026-11 H5).
     *
     * "Not yet marked" keeps two people submitting the same form in the same
     * moment from both claiming the newer row. 0 when Elementor is not storing
     * submissions (nothing to mark, and nothing for a backfill to find).
     */
    public static function latestUnsyncedElementorId(string $formId): int
    {
        if ($formId === '') {
            return 0;
        }

        global $wpdb;
        $submissions = $wpdb->prefix . 'e_submissions';

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $submissions)) !== $submissions) {
            return 0;
        }

        $ids = array_map('intval', (array) $wpdb->get_col(
            $wpdb->prepare(
                'SELECT id FROM %i WHERE element_id = %s AND created_at_gmt >= %s ORDER BY id DESC LIMIT 5',
                $submissions,
                $formId,
                gmdate('Y-m-d H:i:s', time() - 2 * MINUTE_IN_SECONDS)
            )
        ));

        if ($ids === []) {
            return 0;
        }

        $synced = self::filterSynced($ids);
        foreach ($ids as $id) {
            if (!isset($synced[$id])) {
                return $id;
            }
        }

        return 0;
    }

    /** Record one submission as pushed. Idempotent. */
    public static function mark(int $submissionId): void
    {
        if ($submissionId <= 0) {
            return;
        }

        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                'INSERT IGNORE INTO %i (submission_id, synced_at) VALUES (%d, %s)',
                self::table(),
                $submissionId,
                current_time('mysql', true)
            )
        );
    }

    /**
     * Which of these ids have already been pushed.
     *
     * One query for the whole chunk rather than one per row, and returned as a
     * lookup map because the caller only ever asks "is this one in there".
     *
     * @param list<int> $submissionIds
     * @return array<int, true>
     */
    public static function filterSynced(array $submissionIds): array
    {
        $submissionIds = array_values(array_unique(array_filter(
            array_map('intval', $submissionIds),
            static fn(int $id): bool => $id > 0
        )));

        if ($submissionIds === []) {
            return [];
        }

        global $wpdb;

        $rows = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT submission_id FROM %i WHERE FIND_IN_SET(submission_id, %s)',
                self::table(),
                implode(',', $submissionIds)
            )
        );

        $out = [];
        foreach ($rows as $id) {
            $out[(int) $id] = true;
        }

        return $out;
    }

    /** Forget one submission, so the next pass pushes it again. */
    public static function forget(int $submissionId): void
    {
        if ($submissionId <= 0) {
            return;
        }

        global $wpdb;

        $wpdb->delete(self::table(), ['submission_id' => $submissionId], ['%d']);
    }

    public static function count(): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', self::table()));
    }

    /**
     * ⚠ DELETE, not TRUNCATE. TRUNCATE is DDL: MySQL commits the surrounding
     * transaction implicitly to run it, which detonates WordPress's test suite
     * (every test runs in a transaction that is rolled back, so the commit takes
     * the fixtures with it) and would defeat any transaction a host wrapped an
     * uninstall in. The row counts here are small enough that the speed
     * difference is not worth the semantics.
     */
    public static function reset(): void
    {
        global $wpdb;

        $wpdb->query($wpdb->prepare('DELETE FROM %i', self::table()));
    }

    /**
     * One-time import of the pre-0.44.0 option, then drop it.
     *
     * Chunked into multi-row inserts because the option can legitimately hold
     * 50 000 ids and one statement per id would be 50 000 round-trips on an
     * upgrade request.
     *
     * 🔑 The INSERT is ONE literal statement with a fixed number of value
     * tuples, not a generated placeholder list — a built query is what the
     * wp.org reviewers' scanner reports as unprepared. A short final batch is
     * padded by repeating its first id; submission_id is the PRIMARY KEY and
     * the statement is INSERT IGNORE, so the repeats are no-ops.
     */
    public static function migrateFromOption(): void
    {
        $legacy = get_option(Plugin::OPTION_SYNCED_SUBMISSIONS, null);

        if (!is_array($legacy)) {
            return;
        }

        if ($legacy !== []) {
            global $wpdb;
            $now = current_time('mysql', true);

            $ids = array_values(array_filter(
                array_map('intval', array_keys($legacy)),
                static fn(int $id): bool => $id > 0
            ));

            foreach (array_chunk($ids, 10) as $batch) {
                $b = array_pad($batch, 10, $batch[0]);

                $wpdb->query(
                    $wpdb->prepare(
                        'INSERT IGNORE INTO %i (submission_id, synced_at) VALUES '
                        . '(%d, %s), (%d, %s), (%d, %s), (%d, %s), (%d, %s), '
                        . '(%d, %s), (%d, %s), (%d, %s), (%d, %s), (%d, %s)',
                        self::table(),
                        $b[0], $now, $b[1], $now, $b[2], $now, $b[3], $now, $b[4], $now,
                        $b[5], $now, $b[6], $now, $b[7], $now, $b[8], $now, $b[9], $now
                    )
                );
            }
        }

        delete_option(Plugin::OPTION_SYNCED_SUBMISSIONS);
    }
}
