<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\Core\Async\DeadLetterLog;
use GatherGrove\Core\Async\JobRunner;

final class Plugin
{
    /**
     * Action Scheduler hook the core JobRunner retry layer drives for a failed
     * Notion write. Registered in boot(); enqueued from SubmissionSyncer.
     */
    public const RETRY_HOOK = 'gather_grove_notion_sync_retry';

    /** Recurring refresh of the Notion pages mirrored for wiki tabs (§2.11). */
    public const PAGE_REFRESH_HOOK = 'gather_grove_notion_sync_refresh_pages';

    /** How stale a mirrored page may get. */
    public const PAGE_REFRESH_TTL = 900;

    /** Pages refreshed per pass — bounded so one pass cannot run away. */
    public const PAGE_REFRESH_BATCH = 10;

    /**
     * Pre-0.38.0 retry hook name. Action Scheduler actions enqueued before the
     * upgrade still carry it, so boot() registers the same handler under both
     * names for one release. uninstall.php already unschedules both.
     */
    public const LEGACY_RETRY_HOOK = 'notion_sync_retry';

    public const OPTION_TOKEN           = 'gather_grove_notion_sync_token';
    public const OPTION_DATABASE_ID     = 'gather_grove_notion_sync_database_id';
    public const OPTION_FORM_MODE       = 'gather_grove_notion_sync_form_mode';
    public const OPTION_SELECTED_FORMS  = 'gather_grove_notion_sync_selected_forms';
    public const OPTION_MANUAL_FORM_IDS = 'gather_grove_notion_sync_manual_form_ids';
    public const OPTION_SHARED_FIELDS   = 'gather_grove_notion_sync_shared_fields';
    public const OPTION_KNOWN_FORMS              = 'gather_grove_notion_sync_known_forms';
    public const OPTION_DEDUP_ENABLED            = 'gather_grove_notion_sync_dedup_enabled';
    public const OPTION_DEDUP_KEY                = 'gather_grove_notion_sync_dedup_key';
    public const OPTION_SYNCED_SUBMISSIONS       = 'gather_grove_notion_sync_synced_submissions';
    public const OPTION_LAST_CONNECTION_TEST     = 'gather_grove_notion_sync_last_connection_test';
    public const OPTION_SCHEMA_VERSION           = 'gather_grove_notion_sync_schema_version';
    public const OPTION_FORM_DATABASE_OVERRIDES  = 'gather_grove_notion_sync_form_database_overrides';
    public const OPTION_COLUMN_RENAMES           = 'gather_grove_notion_sync_column_renames';
    public const OPTION_COLUMN_RENAMES_PER_DB    = 'gather_grove_notion_sync_column_renames_per_db';
    public const OPTION_FORM_FIELD_OVERRIDES     = 'gather_grove_notion_sync_form_field_overrides';
    public const OPTION_FORM_FIELD_SNAPSHOTS     = 'gather_grove_notion_sync_form_field_snapshots';
    public const OPTION_OAUTH_WORKSPACE          = 'gather_grove_notion_sync_oauth_workspace';
    // Sources UI (v0.30.0): per-source enable/disable + per-source DB routing.
    public const OPTION_SOURCE_DISABLED          = 'gather_grove_notion_sync_source_disabled';
    public const OPTION_SOURCE_DATABASE          = 'gather_grove_notion_sync_source_database';
    public const OPTION_ONBOARDING_DISMISSED     = 'gather_grove_notion_sync_onboarding_dismissed';
    /** The current run of failed syncs, while there is one ({@see SyncHealth}). */
    public const OPTION_SYNC_HEALTH              = 'gather_grove_notion_sync_health';
    public const TRANSIENT_SCHEMA                = 'gather_grove_notion_sync_schema_cache';

    /**
     * Legacy (pre-v5) option names that the canonical-identifier migration in
     * migrateLegacyIdentifiers() copies to the `gather_grove_notion_sync_*` prefix. The
     * canonical key is always `'gather_grove_' . $legacy`.
     */
    private const LEGACY_OPTIONS = [
        'notion_sync_token',
        'notion_sync_database_id',
        'notion_sync_form_mode',
        'notion_sync_selected_forms',
        'notion_sync_manual_form_ids',
        'notion_sync_shared_fields',
        'notion_sync_known_forms',
        'notion_sync_dedup_enabled',
        'notion_sync_dedup_key',
        'notion_sync_synced_submissions',
        'notion_sync_last_connection_test',
        'notion_sync_schema_version',
        'notion_sync_form_database_overrides',
        'notion_sync_column_renames',
        'notion_sync_column_renames_per_db',
        'notion_sync_form_field_overrides',
        'notion_sync_form_field_snapshots',
        'notion_sync_oauth_workspace',
    ];

    /**
     * Every option key 0.52.0 moved off the short `gg_notion_sync_` prefix.
     * migratePre052Identifiers() copies each from its pre052Name().
     *
     * ⚠ Add a new option here only if it ever shipped under the old prefix.
     */
    private const PRE_052_OPTIONS = [
        self::OPTION_TOKEN,
        self::OPTION_DATABASE_ID,
        self::OPTION_FORM_MODE,
        self::OPTION_SELECTED_FORMS,
        self::OPTION_MANUAL_FORM_IDS,
        self::OPTION_SHARED_FIELDS,
        self::OPTION_KNOWN_FORMS,
        self::OPTION_DEDUP_ENABLED,
        self::OPTION_DEDUP_KEY,
        self::OPTION_SYNCED_SUBMISSIONS,
        self::OPTION_LAST_CONNECTION_TEST,
        self::OPTION_FORM_DATABASE_OVERRIDES,
        self::OPTION_COLUMN_RENAMES,
        self::OPTION_COLUMN_RENAMES_PER_DB,
        self::OPTION_FORM_FIELD_OVERRIDES,
        self::OPTION_FORM_FIELD_SNAPSHOTS,
        self::OPTION_OAUTH_WORKSPACE,
        self::OPTION_SOURCE_DISABLED,
        self::OPTION_SOURCE_DATABASE,
        self::OPTION_ONBOARDING_DISMISSED,
        Integrations\WebhookEndpoint::OPTION_SECRET,
        // Last, because its presence is the gate: a run interrupted part-way
        // still finds it and finishes on the next request.
        self::OPTION_SCHEMA_VERSION,
    ];

    /** Sentinel default for get_option() existence checks. */
    private const OPTION_ABSENT = "\0__gg_ns_absent__\0";

    /**
     * Whitelist of Notion property types the per-form field-mapper UI exposes
     * as override choices. Keys match Notion's property `type` strings.
     *
     * Excluded:
     *   - `title` (one per database; system-managed by SubmissionSyncer)
     *   - `people`, `relation`, `formula`, `rollup`, `created_by`, etc.
     *     (require config we can't infer from a form field)
     */
    public const OVERRIDABLE_NOTION_TYPES = [
        'rich_text'    => 'Rich text',
        'number'       => 'Number',
        'url'          => 'URL',
        'email'        => 'Email',
        'phone_number' => 'Phone',
        'date'         => 'Date',
        'select'       => 'Select (single)',
        'multi_select' => 'Multi-select',
        'checkbox'     => 'Checkbox',
        'files'        => 'Files & media',
    ];

    public const FIELD_SCOPE_SHARED = 'shared';
    public const FIELD_SCOPE_FORM   = 'form';
    public const FIELD_SCOPE_SKIP   = 'skip';

    public const OVERRIDABLE_FIELD_SCOPES = [
        self::FIELD_SCOPE_SHARED => 'Shared (bare label)',
        self::FIELD_SCOPE_FORM   => 'Form-specific (prefixed)',
        self::FIELD_SCOPE_SKIP   => 'Skip this field',
    ];

    /**
     * Translated display labels for the two maps above.
     *
     * The constants stay the canonical key => English map because three call
     * sites use them purely as key-validity lookups (`array_key_exists`), and a
     * validity check must not depend on a loaded textdomain. Only the *display*
     * is lazy: PHP forbids a function call in a constant expression, so a
     * `__()` cannot live in the array literal, and translating at class-load
     * time would land before `init` and trip WP 6.7+'s
     * `_load_textdomain_just_in_time` notice — §8's exact trap. These are
     * called from render methods, which run long after `init`.
     *
     * @return array<string,string>
     */
    public static function notionTypeLabels(): array
    {
        return [
            'rich_text'    => __('Rich text', 'gather-grove-notion-sync'),
            'number'       => __('Number', 'gather-grove-notion-sync'),
            'url'          => __('URL', 'gather-grove-notion-sync'),
            'email'        => __('Email', 'gather-grove-notion-sync'),
            'phone_number' => __('Phone', 'gather-grove-notion-sync'),
            'date'         => __('Date', 'gather-grove-notion-sync'),
            'select'       => __('Select (single)', 'gather-grove-notion-sync'),
            'multi_select' => __('Multi-select', 'gather-grove-notion-sync'),
            'checkbox'     => __('Checkbox', 'gather-grove-notion-sync'),
            'files'        => __('Files & media', 'gather-grove-notion-sync'),
        ];
    }

    /** @return array<string,string> */
    public static function fieldScopeLabels(): array
    {
        return [
            self::FIELD_SCOPE_SHARED => __('Shared (bare label)', 'gather-grove-notion-sync'),
            self::FIELD_SCOPE_FORM   => __('Form-specific (prefixed)', 'gather-grove-notion-sync'),
            self::FIELD_SCOPE_SKIP   => __('Skip this field', 'gather-grove-notion-sync'),
        ];
    }

    public const SCHEMA_VERSION = '8';

    /**
     * Pre-v6 retry-queue table name (both the canonical gg_ prefix and the
     * legacy notion_sync_ prefix), retired when retries moved to the core
     * JobRunner. Kept only to drop them in the v6 schema migration.
     */
    private const RETRY_QUEUE_TABLE        = 'gg_notion_sync_retry_queue';
    private const RETRY_QUEUE_TABLE_LEGACY = 'notion_sync_retry_queue';

    public const FORM_MODE_ALL      = 'all';
    public const FORM_MODE_SELECTED = 'selected';

    public const SYS_FORM_NAME        = 'Form Name';
    public const SYS_FORM_ID          = 'Form ID';
    public const SYS_SUBMITTED_AT     = 'Submitted At';
    public const SYS_SOURCE_URL       = 'Source URL';
    public const SYS_FORMS_SUBMITTED  = 'Forms Submitted';
    public const SYS_SUBMISSION_COUNT = 'Submission Count';
    public const SYS_FIRST_SUBMITTED  = 'First Submitted';

    public const DEFAULT_SHARED_FIELDS = "Email\nPhone\nPhone Number";

    /**
     * Field types that are never synced — spam traps and layout, not answers.
     *
     * ⚠ One list, four readers. It was four copies (PropertyMapper,
     * SubmissionSyncer's page body, and FormInspector twice), which is a drift
     * waiting to happen in a specific and confusing direction: adding a spam
     * field type to the mapper while the Forms tab's preview kept showing it.
     */
    public const EXCLUDED_FIELD_TYPES = ['recaptcha', 'recaptcha_v3', 'honeypot', 'step', 'html'];

    /**
     * The configured shared-field names, one per line, blanks dropped.
     *
     * 🔑 Shared by SubmissionSyncer (what the sync DOES) and FormInspector
     * (what the Forms tab says it WILL do). They were byte-identical private
     * copies, and the preview lying about the sync is the exact failure that
     * costs a user their trust in the screen.
     *
     * @return list<string>
     */
    public static function sharedFields(): array
    {
        $raw   = (string) get_option(self::OPTION_SHARED_FIELDS, self::DEFAULT_SHARED_FIELDS);
        $lines = preg_split('/\R+/', $raw) ?: [];

        $out = [];
        foreach ($lines as $line) {
            $name = trim($line);
            if ($name !== '') {
                $out[] = $name;
            }
        }

        return $out;
    }

    /**
     * The page a submission came from, or null if it is not a usable URL.
     *
     * 🚨 Two copies, and they had already diverged: AbstractIntegration
     * wp_unslash'd the header and FormHandler did not — so the Elementor live
     * path, the plugin's primary path, stored a slash-escaped URL whenever the
     * referer contained a quote.
     */
    public static function refererUrl(): ?string
    {
        $referer = isset($_SERVER['HTTP_REFERER'])
            ? (string) wp_unslash($_SERVER['HTTP_REFERER']) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated as a URL and escaped below.
            : '';

        if ($referer === '' || filter_var($referer, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return esc_url_raw($referer);
    }
    public const DEFAULT_DEDUP_KEY     = 'Email';

    /**
     * Register the plugin's text domain.
     *
     * §8 of ecosystem-conventions requires this and Notion Sync never had it, so
     * every one of its ~6 translatable strings was unreachable to a
     * translator. The failure is invisible by construction: an untranslated
     * string renders perfectly, in English, so nothing in the build, the tests
     * or CI could ever have said so. The Text Domain header alone does NOT
     * register the path.
     *
     * ⚠ Deferred to `init`, NOT called inline. WP 6.7+ emits a
     * `_load_textdomain_just_in_time` `_doing_it_wrong` notice when a
     * textdomain loads earlier, and boot() runs at `plugins_loaded`. Priority 1
     * so our own `init` callbacks, which translate as they register, still see
     * a loaded domain.
     */
    private function loadTextdomain(): void
    {
        add_action(
            'init',
            static function (): void {
                load_plugin_textdomain(
                    'gather-grove-notion-sync',
                    false,
                    dirname(plugin_basename(GATHER_GROVE_NOTION_SYNC_PLUGIN_FILE)) . '/languages'
                );
            },
            1
        );
    }

    public function boot(): void
    {
        $this->loadTextdomain();

        $tokenStore = new TokenStore();
        $this->maybeInstall($tokenStore);

        $client          = new NotionClient($tokenStore);
        $schemaManager   = new SchemaManager($client);
        $formRegistry    = new FormRegistry();
        $logger          = new Logger();
        $databaseRouter  = new DatabaseRouter();
        $columnRenamer   = new ColumnRenamer();
        $formDefinitions = new FormDefinitionResolver();
        $formInspector   = new FormInspector($formRegistry, $formDefinitions, $databaseRouter, $schemaManager, $columnRenamer);
        // Admin Shell integration (admin-shell-contract.md, ADR 0001). Detect the
        // shell once — GG_Core_Loader brings the Registry class up at
        // plugins_loaded:0, so class_exists is reliable here at :10. The Settings
        // page renders in both modes; AdminContext tells it which slug/parent it
        // currently lives under so its tab links, redirects, and asset gates resolve.
        // Resolved BEFORE the consumers below: OAuthConnect and SourcesScreen both
        // build admin URLs, so they need the context too — hard-coding the
        // standalone slug sends shell-present sites to a page that isn't
        // registered, which WP rejects with "not allowed to access this page".
        $shellPresent = class_exists('\\GatherGrove\\Core\\Admin\\Shell\\Registry')
            || class_exists('\\GatherGrove\\Booking\\Admin\\Shell\\Registry');
        $adminContext = $shellPresent ? Admin\AdminContext::modular() : Admin\AdminContext::standalone();

        $syncHealth = new SyncHealth($tokenStore, $adminContext);
        $syncHealth->register();
        $syncer     = new SubmissionSyncer($client, $schemaManager, $logger, $columnRenamer, $syncHealth);
        $backfillRunner = new BackfillRunner($syncer, $formRegistry, $formDefinitions, $databaseRouter);

        $oauthConnect    = new OAuthConnect($tokenStore, $adminContext);
        $oauthConnect->register();

        $integrations  = new Integrations\Registry();
        $sourcesScreen = new Integrations\SourcesScreen($integrations, $databaseRouter, $logger, $client, $adminContext);
        $sourcesScreen->register();

        $activityScreen = new Admin\Screens\ActivityScreen($adminContext, $logger);
        $activityScreen->register();

        $formsScreen = new Admin\Screens\FormsScreen($adminContext, $formInspector, $formDefinitions, $databaseRouter, $client);
        $formsScreen->register();

        $toolsScreen = new Admin\Screens\ToolsScreen($adminContext, $schemaManager, $databaseRouter, $backfillRunner, $formInspector, $formRegistry, $formDefinitions, $syncer, $logger);
        $toolsScreen->register();

        $settings = new Settings($schemaManager, $formRegistry, $tokenStore, $databaseRouter, $client, $columnRenamer, $oauthConnect, $sourcesScreen, $activityScreen, $formsScreen, $toolsScreen, $adminContext);
        $settings->register();
        Admin\Module::bind($settings);

        // Wire the menu via the matching bootstrap inside the contract's
        // plugins_loaded:20 registration window (§2, §7). The standalone path's
        // admin_menu action registered from :20 still runs well before admin_menu fires.
        add_action(
            'plugins_loaded',
            static function () use ($shellPresent): void {
                if ($shellPresent) {
                    Admin\ModularBootstrap::register();
                } else {
                    Admin\StandaloneBootstrap::register();
                }
            },
            20
        );

        (new FormHandler($syncer, $formRegistry, $databaseRouter, $formDefinitions))->register();

        // Public integration surface for non-Elementor sources (gg-forms mu-plugin
        // today, Gather Grove Forms plugin later). See Api + docs/PUBLIC_API.md.
        Api::init($syncer, $databaseRouter, $formRegistry);

        // Bundled inbound integrations: each self-detects its host platform and
        // pushes through Api::record(). The webhook endpoint is REST and off
        // until a secret is configured. See src/Integrations/.
        $integrations->boot();
        (new Integrations\WebhookEndpoint())->register();

        // Core's site-identity notices: what new wp-config.php keys or a new
        // address did to Sync for Notion (core site-identity spec §2, §3.2).
        (new SiteChanges($tokenStore, $adminContext))->register();

        // Core's member/email_changed event → move the member's Notion row to
        // the new address instead of letting the next sync make a second one.
        $emailChangeSync = new EmailChangeSync($tokenStore, $client, $schemaManager, $databaseRouter, $columnRenamer, $logger);
        $emailChangeSync->register();

        // Core's privacy runner (gather_grove/member/export|erase|erased):
        // export and erase the person's local rows, archive their Notion
        // rows. Its own WordPress exporter/eraser only while core's is absent.
        (new MemberPrivacy($tokenStore, $client, $schemaManager, $databaseRouter, $columnRenamer, $emailChangeSync, $logger))->register();

        // Retry failed Notion writes via the core async layer (ADR 0001 §Async,
        // longevity gap #3). JobRunner re-runs this handler with exponential
        // backoff (1m → 5m → 30m → 2h → 12h) up to 5 attempts, scheduling each
        // retry as a discrete Action Scheduler action that fires exactly when
        // due, then dead-letters the job (visible in the Settings retry card).
        // Replaces the hand-rolled gg_notion_sync_retry_queue table + 5-min WP
        // cron poller (retired in 0.34.4). A retry that still fails THROWS so
        // JobRunner owns the backoff/dead-letter decision.
        $retryHandler = static function (string $databaseId, array $payload) use ($syncer): void {
            $payload['source'] = 'retry';
            $result = $syncer->syncFromQueue($databaseId, $payload);
            if (in_array($result, ['created', 'updated', 'skipped'], true)) {
                return;
            }

            // A permanent failure (not connected, revoked token, rejected
            // request) will fail identically on every remaining attempt.
            // Returning instead of throwing ends the job here rather than
            // spending the rest of the ladder — up to 12h of backoff — to
            // arrive at the same answer. The failure is already recorded in
            // the sync log by doSync(); the honest surface for "not
            // connected" is the Settings connection state, not a queue of
            // dead letters. Jobs enqueued before this shipped land here.
            if ($syncer->lastErrorIsPermanent()) {
                return;
            }

            // Thrown for Action Scheduler to record; esc_html() because the message can carry Notion's API text.
            throw new \RuntimeException(esc_html($syncer->getLastError() ?? 'Notion sync failed'));
        };

        $retryOpts = [
            'max_attempts' => 5,
            'backoff'      => [60, 300, 1800, 7200, 43200],
            'group'        => 'notion-sync',
        ];
        JobRunner::register(self::RETRY_HOOK, $retryHandler, $retryOpts);
        // One-release shim: actions scheduled under the pre-0.38.0 hook name
        // still fire after the upgrade. New enqueues only use RETRY_HOOK.
        JobRunner::register(self::LEGACY_RETRY_HOOK, $retryHandler, $retryOpts);
        // And retries queued before 0.52.0, under the short-prefix name.
        JobRunner::register(self::pre052Name(self::RETRY_HOOK), $retryHandler, $retryOpts);

        // ⚠ The wiki-page refresh is NOT on the retry ladder. A submission that
        // fails must eventually dead-letter; a page that fails should keep
        // serving what it already has and simply try again next pass, because a
        // slightly stale class schedule beats an empty tab. So: one recurring
        // pass, no backoff, no dead letters.
        JobRunner::register(
            self::PAGE_REFRESH_HOOK,
            static function () use ($client): void {
                $due = Repository\Pages::due(self::PAGE_REFRESH_TTL, self::PAGE_REFRESH_BATCH);

                if ($due === []) {
                    return;
                }

                $syncer = new Pages\PageSyncer($client);

                foreach ($due as $pageId) {
                    $syncer->sync($pageId);
                }
            },
            ['max_attempts' => 1, 'group' => 'notion-sync']
        );

        // Only schedule the pass when something is actually mirrored. A site
        // that never uses a wiki tab should not carry a recurring action for it.
        add_action('init', static function (): void {
            // ⚠ count(), not all(). This runs on every init, and all() reads
            // the LONGTEXT html of every mirrored page to answer "is there
            // one?".
            if (!Repository\Pages::is_available() || Repository\Pages::count() === 0) {
                return;
            }

            if (function_exists('as_has_scheduled_action')
                && !as_has_scheduled_action(self::PAGE_REFRESH_HOOK, [], 'notion-sync')) {
                as_schedule_recurring_action(
                    time() + 60,
                    self::PAGE_REFRESH_TTL,
                    self::PAGE_REFRESH_HOOK,
                    [],
                    'notion-sync'
                );
            }
        }, 20);
    }

    public static function activate(): void
    {
        // Run before install() so a re-activation after an update doesn't create
        // an empty canonical table that blocks the legacy-table rename.
        self::migrateLegacyIdentifiers();
        self::migratePre052Identifiers();
        Logger::install();
    }

    public static function deactivate(): void
    {
        // Clear the legacy retry-queue cron in case an install is downgrading or
        // deactivating before the v6 schema migration runs. Harmless no-op once
        // the hook is gone (retry scheduling is now Action Scheduler's job).
        wp_clear_scheduled_hook('notion_sync_retry_cron');
    }

    private function maybeInstall(TokenStore $tokenStore): void
    {
        // v4 → v5: flip legacy wp_notion_sync_* tables + notion_sync_* options to
        // the canonical gg_ prefix. Idempotent no-op on fresh / already-migrated
        // installs. Must run *before* the table self-heal below so a freshly
        // self-healed (empty) canonical table can't block the legacy RENAME.
        self::migrateLegacyIdentifiers();

        // 0.52.0: options and scheduled actions move from the short
        // gg_notion_sync_ prefix to gather_grove_notion_sync_ (wp.org review).
        // Self-gating like the one above, and before the schema-version read
        // below, which would otherwise see no version and re-run every step.
        self::migratePre052Identifiers();

        // The version flag is one autoloaded option; the table check is a SHOW
        // TABLES on every request, front end included. So the flag gates it.
        // dbDelta can still fail silently on first install, which is why
        // Logger::record() re-installs the table when an insert finds it gone.
        $current = get_option(self::OPTION_SCHEMA_VERSION);
        if ($current === self::SCHEMA_VERSION) {
            return;
        }

        if (!Logger::tableExists()) {
            Logger::install();
        }

        $tokenStore->migrateIfNeeded();

        // v2 → v3: legacy single-DB schema cache is replaced by per-DB keyed caches.
        if ($current === '2') {
            delete_transient(self::TRANSIENT_SCHEMA);
        }

        // v5 → v6: the hand-rolled retry queue is retired in favour of the core
        // async JobRunner (Action Scheduler + dead-letter log). Drop the bespoke
        // table — both the canonical name and the pre-v5 legacy name, in case an
        // install upgrades through without the rename having run — and clear the
        // orphaned 5-minute WP-cron poller. One-time, idempotent.
        self::dropRetryQueueTable();

        // v6 → v7: the backfill's "already pushed" set moves from a single
        // option row — a megabyte at its 50k cap, read per chunk and written per
        // row — to a table keyed by submission id. Installing first, then
        // importing, so an install that fails here keeps the option and retries
        // on the next request rather than losing the set.
        if (!SyncedSubmissions::tableExists()) {
            SyncedSubmissions::install();
        }
        if (SyncedSubmissions::tableExists()) {
            SyncedSubmissions::migrateFromOption();
        }

        // v7 → v8: the mirrored-page store behind the Communities wiki tab
        // (bundle-handshakes §2.11). Installed unconditionally rather than on
        // first registration, so a sibling's feature gate can ask
        // Repository\Pages::is_available() and get a truthful answer before
        // anybody has registered anything.
        if (!Repository\Pages::tableExists()) {
            Repository\Pages::install();
        }

        update_option(self::OPTION_SCHEMA_VERSION, self::SCHEMA_VERSION);
    }

    /**
     * v4 → v5 canonical-identifier migration: rename the two custom tables from
     * the legacy `{$prefix}notion_sync_*` names to `{$prefix}gather_grove_notion_sync_*`,
     * and copy every `notion_sync_*` option to its `gather_grove_notion_sync_*` key.
     *
     * Idempotent and self-gating: the legacy `notion_sync_schema_version` option
     * only exists on a pre-flip install, so this returns immediately on fresh
     * installs and on every boot after the migration has run. Short-lived
     * transients (schema cache, form definitions, OAuth state) are not migrated —
     * they regenerate under the new keys on demand.
     */
    private static function migrateLegacyIdentifiers(): void
    {
        if (get_option('notion_sync_schema_version', self::OPTION_ABSENT) === self::OPTION_ABSENT) {
            return; // fresh install, or already migrated
        }

        global $wpdb;

        // 1. Rename tables (old → new) only when the old exists and the new
        //    does not, so a re-run never clobbers migrated data.
        $tableRenames = [
            'notion_sync_log' => Logger::TABLE,
        ];
        foreach ($tableRenames as $legacyName => $canonicalName) {
            $old = $wpdb->prefix . $legacyName;
            $new = $wpdb->prefix . $canonicalName;
            $oldExists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old)) === $old;
            $newExists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $new)) === $new;
            if ($oldExists && !$newExists) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time rename on upgrade.
                $wpdb->query($wpdb->prepare('RENAME TABLE %i TO %i', $old, $new));
            }
        }

        // 2. Copy options straight to the current prefix (0.52.0+), then drop
        //    the legacy keys. A pre-v5 install skips the gg_ stage entirely.
        foreach (self::LEGACY_OPTIONS as $legacyKey) {
            $value = get_option($legacyKey, self::OPTION_ABSENT);
            if ($value === self::OPTION_ABSENT) {
                continue;
            }
            if (get_option('gather_grove_' . $legacyKey, self::OPTION_ABSENT) === self::OPTION_ABSENT) {
                update_option('gather_grove_' . $legacyKey, $value);
            }
            delete_option($legacyKey);
        }

        // 3. Drop the legacy single-DB schema cache transient (regenerates lazily).
        delete_transient('notion_sync_schema_cache');
    }

    /**
     * The name a current identifier had before 0.52.0, when every option,
     * transient and hook carried the short `gg_notion_sync_` prefix.
     *
     * Derived rather than listed so the old names exist only as the inverse of
     * the current ones: nothing new can be written under them by accident.
     */
    public static function pre052Name(string $current): string
    {
        return 'gg_' . substr($current, strlen('gather_grove_'));
    }

    /**
     * 0.52.0 prefix migration: copy every option to its
     * `gather_grove_notion_sync_*` key, and move the recurring page-refresh
     * action to its new hook name.
     *
     * Self-gating on the pre-0.52 schema-version option, which is copied last:
     * a fresh install and every request after the migration pay one
     * (notoptions-cached) get_option(). A value already present under the new
     * key wins. That only happens if an install ran 0.52.0, went back to
     * 0.51.x and came forward again, and the newer value is the one to keep.
     *
     * Tables keep their `gg_notion_sync_*` names on purpose: renaming a table
     * holding a studio's sync history is a risk the prefix does not justify.
     * Short-lived transients are not copied; they regenerate under the new keys
     * and the old ones expire.
     */
    private static function migratePre052Identifiers(): void
    {
        if (get_option(self::pre052Name(self::OPTION_SCHEMA_VERSION), self::OPTION_ABSENT) === self::OPTION_ABSENT) {
            return; // fresh install, or already migrated
        }

        foreach (self::PRE_052_OPTIONS as $key) {
            $oldKey = self::pre052Name($key);
            $value  = get_option($oldKey, self::OPTION_ABSENT);
            if ($value === self::OPTION_ABSENT) {
                continue;
            }
            if (get_option($key, self::OPTION_ABSENT) === self::OPTION_ABSENT) {
                update_option($key, $value);
            }
            delete_option($oldKey);
        }

        // The recurring refresh is rescheduled under PAGE_REFRESH_HOOK by the
        // init check in boot(). Retries queued under the old name drain through
        // the handler boot() still registers for it.
        //
        // ⚠ This runs from boot(), before Action Scheduler's data store exists,
        // and AS answers an early call with a _doing_it_wrong notice (seen under
        // WP_DEBUG on the 0.51.4 → 0.52.0 upgrade). So wait for it.
        $unschedule = static function (): void {
            as_unschedule_all_actions(self::pre052Name(self::PAGE_REFRESH_HOOK), [], 'notion-sync');
        };
        if (did_action('action_scheduler_init')) {
            $unschedule();
        } else {
            add_action('action_scheduler_init', $unschedule);
        }

        // Parked failures keep showing on the Tools tab, which counts by hook.
        if (class_exists(DeadLetterLog::class) && DeadLetterLog::table_exists()) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time rename of this plugin's rows in core's table.
            $wpdb->query($wpdb->prepare(
                'UPDATE %i SET hook = %s WHERE hook = %s',
                DeadLetterLog::table(),
                self::RETRY_HOOK,
                self::pre052Name(self::RETRY_HOOK)
            ));
        }

        delete_transient(self::pre052Name(self::TRANSIENT_SCHEMA));
        delete_transient(self::pre052Name(FormDefinitionResolver::TRANSIENT_KEY));
    }

    /**
     * v6 retirement of the hand-rolled retry queue: drop the bespoke table
     * (canonical and pre-v5 legacy names) and clear its orphaned WP-cron poller.
     * Retries now ride the core JobRunner (Action Scheduler + dead-letter log).
     * Idempotent — safe to re-run; a missing table is a no-op.
     */
    private static function dropRetryQueueTable(): void
    {
        global $wpdb;

        foreach ([self::RETRY_QUEUE_TABLE, self::RETRY_QUEUE_TABLE_LEGACY] as $name) {
            $table = $wpdb->prefix . $name;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- retiring a table this plugin created.
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $table));
        }

        wp_clear_scheduled_hook('notion_sync_retry_cron');
    }
}
