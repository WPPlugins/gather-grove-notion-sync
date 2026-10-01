<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Public integration surface for OTHER plugins/code (e.g. the gg-forms
 * mu-plugin, and later the Gather Grove Forms plugin) to push a submission
 * into Notion without coupling to this plugin's internal class graph.
 *
 * Two equivalent entry points:
 *   - do_action('gather_grove/notion_sync/submission', $payload)  // fire-and-forget
 *   - gather_grove_notion_record($payload): string                // returns the result
 *
 * The short-prefix alias deprecated in 0.28.0 was removed in 0.52.0. No
 * Gather Grove plugin ever fired it, and wp.org's review counts it as a
 * too-short prefix.
 *
 * Payload shape (same contract SubmissionSyncer::sync() consumes):
 *   [
 *     'formId'      => string,   // stable slug, used for routing + dedup scope
 *     'formName'    => string,   // human label, becomes the Notion "Form Name"
 *     'fields'      => list<[ 'id'=>string, 'title'=>string, 'type'=>string,
 *                             'multiple'=>bool, 'value'=>mixed ]>,
 *     'sourceUrl'   => ?string,
 *     'submittedAt' => ?int|?string, // unix timestamp, or a date string;
 *                                    // defaults to now. See
 *                                    // SubmissionSyncer::normalizeSubmittedAt()
 *                                    // — an unreadable or implausible value
 *                                    // falls back to now rather than being
 *                                    // cast into nonsense.
 *     'submissionId'=> ?int,     // optional local id, recorded in the sync log
 *   ]
 *
 * `field.type` accepts the same tokens the Elementor path emits
 * (email, tel, url, number, date, select, checkbox, textarea, text, …);
 * anything unknown maps to Notion rich_text. See PropertyMapper.
 *
 * The destination database is resolved exactly like a live Elementor
 * submission: per-form override first, then the global default. If no
 * database is configured (plugin not connected yet), record() returns
 * 'disabled' and nothing is sent — the caller stays responsible for its
 * own durable storage.
 */
final class Api
{
    /** Canonical fire-and-forget ingress action — gather_grove/<plugin>/<event>. */
    public const ACTION = 'gather_grove/notion_sync/submission';

    /**
     * Fire-and-forget upsert ingress — bundle-handshakes.md §2.N+4.
     *
     * ⚠ `notion_sync/`, not `notion/`. The Pulse spec said the latter in three
     * places; settled in core 2026-09-03 before either side built against it,
     * because the namespace comes from the plugin slug and not from the vendor
     * being integrated with.
     */
    public const ACTION_UPSERT = 'gather_grove/notion_sync/upsert_row';

    private static ?SubmissionSyncer $syncer = null;
    private static ?DatabaseRouter $router = null;
    private static ?FormRegistry $formRegistry = null;

    /**
     * Wired once from Plugin::boot() with the already-constructed services so
     * external callers reuse the same syncer (retry queue, logger, schema cache)
     * as the live Elementor path.
     *
     * $formRegistry is optional only so an older caller passing two arguments
     * still works; Plugin::boot() always supplies it. Without it, forms arriving
     * through this API stay invisible in the admin — see record().
     */
    public static function init(SubmissionSyncer $syncer, DatabaseRouter $router, ?FormRegistry $formRegistry = null): void
    {
        self::$syncer = $syncer;
        self::$router = $router;
        self::$formRegistry = $formRegistry;
        add_action(self::ACTION, [self::class, 'handleAction'], 10, 1);
        add_action(self::ACTION_UPSERT, [self::class, 'handleUpsertAction'], 10, 1);
    }

    /**
     * @param mixed $payload
     */
    public static function handleUpsertAction(mixed $payload): void
    {
        if (is_array($payload)) {
            self::upsert_row($payload);
        }
    }

    /**
     * Action-hook adapter. do_action() discards return values, so callers that
     * want the result string should use gather_grove_notion_record() instead.
     *
     * @param array<string,mixed> $payload
     */
    public static function handleAction(array $payload): void
    {
        self::record($payload);
    }

    /**
     * Primary entry point.
     *
     * @param array<string,mixed> $payload
     * @return 'created'|'updated'|'failed'|'skipped'|'disabled'
     */
    public static function record(array $payload): string
    {
        if (self::$syncer === null || self::$router === null) {
            // boot() hasn't run yet (called too early) — treat as not configured.
            return 'disabled';
        }

        $formId = (string) ($payload['formId'] ?? '');
        $source = (string) ($payload['source'] ?? '');

        // Register the form BEFORE resolving a database, and regardless of the
        // outcome. The admin's Forms tab lists exactly what FormRegistry knows,
        // and until now only FormHandler (the Elementor Pro hook) ever recorded
        // anything — so every other source was invisible there: this API's
        // callers, and with them Booking, CF7, Fluent Forms, WPForms, WooCommerce
        // and the webhook, all of which push through here. gathergrove.io synced
        // the `booking` form a thousand times and its Forms tab stayed empty.
        //
        // Registering before the resolve is deliberate. A form that arrives while
        // no database is configured is precisely the one the studio needs to SEE,
        // because being listed is what gives it a row to attach a per-form
        // database override to. Recording it is an idempotent upsert of
        // (name, last_seen), so repeat submissions just refresh the timestamp.
        self::$formRegistry?->record($formId, (string) ($payload['formName'] ?? ''), $source !== '' ? $source : 'api');

        $databaseId = self::$router->resolve($formId, $source);
        if ($databaseId === '') {
            return 'disabled';
        }

        // Normalize the field list defensively so a malformed caller can't fatal
        // the syncer; mirror FormHandler::normalizeFields()'s output shape.
        $payload['fields'] = self::normalizeFields($payload['fields'] ?? []);
        if (!isset($payload['source']) || $payload['source'] === '') {
            $payload['source'] = 'api';
        }

        return self::$syncer->sync($databaseId, $payload);
    }

    /**
     * Create or update ONE row in a Notion database, matched on a named column.
     *
     * ## 🔑 Why this exists beside record()
     *
     * `record()` is a *submission*: it appends a transcript to the page body,
     * stamps Submitted At, counts Forms Submitted, and merges only if the site
     * has dedup switched on. That is right for a form entry and wrong for a
     * projection — a member's lifecycle stage is not an event that happened, it
     * is a current value, and writing it as a submission would grow a page body
     * of "Stage: Lead / Stage: Lead / Stage: Member" forever.
     *
     * An upsert names the column it matches on, always merges, and writes no
     * transcript. It is the handshake `bundle-handshakes.md` §2.N+4 needs for
     * Pulse's debounced member summaries, and it is useful to anyone with a
     * table to project.
     *
     * ⚠ Everything underneath is unchanged: the same schema auto-extension,
     * the same rename map, the same retry ladder, the same activity log. This
     * is a different WAY IN, not a second pipeline.
     *
     * ```php
     * gather_grove_notion_upsert_row( [
     *     'source'  => 'pulse',                 // routes to a database
     *     'matchOn' => 'Email',                 // the column that identifies the row
     *     'row'     => [ 'Email' => 'ada@example.com', 'Stage' => 'Member' ],
     *     'title'   => 'Ada Lovelace',          // optional, the row's title; used only on create
     *     'formName'=> 'Gather Grove Pulse',    // optional, the stable source label
     * ] );
     * ```
     *
     * ⚠ `title` names the ROW, `formName` names where it came from. They were
     * once the same value: the member's name went into Form Name and the Forms
     * Submitted tags, and renamed the source under Discovered forms after
     * whichever member synced last. `formName` defaults to the form id.
     *
     * @param array<string,mixed> $payload
     * @return 'created'|'updated'|'failed'|'skipped'|'disabled'
     */
    public static function upsert_row(array $payload): string
    {
        $matchOn = trim((string) ($payload['matchOn'] ?? ''));
        $row     = $payload['row'] ?? null;

        // ⚠ Refused rather than guessed at. Without a match column this would
        // silently become "append a new row every time", which is the one
        // outcome an upsert must never produce.
        if ($matchOn === '' || !is_array($row) || $row === []) {
            return 'skipped';
        }

        $fields = [];

        foreach ($row as $column => $value) {
            $column = trim((string) $column);

            if ($column === '') {
                continue;
            }

            $fields[] = [
                'id'       => sanitize_key($column),
                'title'    => $column,
                // ⚠ 'select' + multiple is what PropertyMapper turns into a
                // Notion multi_select; there is no 'multiselect' type token.
                'type'     => is_array($value) ? 'select' : 'text',
                'multiple' => is_array($value),
                'value'    => $value,
            ];
        }

        $source   = (string) ($payload['source'] ?? 'api');
        $formId   = (string) ($payload['formId'] ?? $source);
        $formName = trim((string) ($payload['formName'] ?? ''));

        return self::record([
            // 🔑 scope: 'shared' on every column. A row projected from another
            // plugin must land in the columns it names — `Stage`, not
            // `Pulse: Stage`. The form-name prefix exists to stop two forms
            // colliding, and there is no form here.
            'formId'      => $formId,
            'formName'    => $formName !== '' ? $formName : $formId,
            'title'       => (string) ($payload['title'] ?? ''),
            'fields'      => $fields,
            'sourceUrl'   => $payload['sourceUrl'] ?? null,
            'submittedAt' => $payload['submittedAt'] ?? null,
            'source'      => $source,
            'dedupKey'    => $matchOn,
            'upsert'      => true,
        ]);
    }

    /**
     * @param mixed $fields
     * @return list<array{id:string,title:string,type:string,multiple:bool,value:mixed}>
     */
    private static function normalizeFields(mixed $fields): array
    {
        if (!is_array($fields)) {
            return [];
        }
        $out = [];
        foreach ($fields as $key => $field) {
            if (!is_array($field)) {
                continue;
            }
            $out[] = [
                'id'       => (string) ($field['id'] ?? $key),
                'title'    => (string) ($field['title'] ?? ''),
                'type'     => (string) ($field['type'] ?? 'text'),
                'multiple' => !empty($field['multiple']),
                'value'    => $field['value'] ?? '',
            ];
        }
        return $out;
    }
}
