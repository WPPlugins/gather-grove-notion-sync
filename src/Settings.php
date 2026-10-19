<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\Core\Async\DeadLetterLog;
use GatherGrove\NotionSync\Admin\Ui;
use GatherGrove\Core\Brand\ElementorGlobals;
use GatherGrove\Core\Brand\StyleBridge;

final class Settings extends Admin\Screen
{
    public const OPTION_GROUP   = 'gather_grove_notion_sync_settings';

    public function __construct(
        private readonly SchemaManager $schemaManager,
        private readonly FormRegistry $formRegistry,
        private readonly TokenStore $tokenStore,
        private readonly DatabaseRouter $databaseRouter,
        private readonly NotionClient $client,
        private readonly ColumnRenamer $columnRenamer,
        private readonly OAuthConnect $oauthConnect,
        private readonly Integrations\SourcesScreen $sourcesScreen,
        private readonly Admin\Screens\ActivityScreen $activityScreen,
        private readonly Admin\Screens\FormsScreen $formsScreen,
        private readonly Admin\Screens\ToolsScreen $toolsScreen,
        Admin\AdminContext $ctx,
    ) {
        parent::__construct($ctx);
    }

    public function register(): void
    {
        add_action('admin_init', [$this, 'registerSettings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets']);
        add_filter('admin_body_class', [$this, 'filterAdminBodyClass']);
        add_action('admin_notices', [$this, 'maybeShowNotice']);
        add_action('wp_ajax_gather_grove_notion_sync_search_pages', [$this, 'ajaxSearchPages']);
        add_action('wp_ajax_gather_grove_notion_sync_search_databases', [$this, 'ajaxSearchDatabases']);
        add_action('wp_ajax_gather_grove_notion_sync_create_database', [$this, 'ajaxCreateDatabase']);
        add_action('wp_ajax_gather_grove_notion_sync_dismiss_onboarding', [$this, 'ajaxDismissOnboarding']);
    }

    public function ajaxSearchPages(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_create_db');

        $query = isset($_POST['query']) ? sanitize_text_field((string) wp_unslash($_POST['query'])) : '';
        $pages = $this->client->searchPages($query);

        if ($pages === [] && $this->client->getLastError() !== null) {
            wp_send_json_error($this->client->getLastError());
        }
        wp_send_json_success(['pages' => $pages]);
    }

    public function ajaxSearchDatabases(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_create_db');

        $query     = isset($_POST['query']) ? sanitize_text_field((string) wp_unslash($_POST['query'])) : '';
        $databases = $this->client->searchDatabases($query);

        if ($databases === [] && $this->client->getLastError() !== null) {
            wp_send_json_error($this->client->getLastError());
        }
        wp_send_json_success(['databases' => $databases]);
    }

    public function ajaxCreateDatabase(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_create_db');

        $parentId = isset($_POST['parent_id']) ? sanitize_text_field((string) wp_unslash($_POST['parent_id'])) : '';
        $title    = isset($_POST['title']) ? sanitize_text_field((string) wp_unslash($_POST['title'])) : '';
        if ($title === '') {
            $title = 'Form Submissions';
        }
        if ($parentId === '') {
            wp_send_json_error('Pick a parent page first.');
        }

        $newDbId = $this->client->createDatabase($parentId, $title);
        if ($newDbId === null) {
            wp_send_json_error($this->client->getLastError() ?? 'Database creation failed.');
        }

        $autoSetAsDefault = false;
        if ($this->databaseRouter->defaultDatabaseId() === '') {
            update_option(Plugin::OPTION_DATABASE_ID, $newDbId, false);
            $autoSetAsDefault = true;
        }

        wp_send_json_success([
            'database_id'        => $newDbId,
            'auto_set_as_default' => $autoSetAsDefault,
        ]);
    }

    /**
     * Creates a Notion database for one specific form and stores it as that form's
     * database override in a single step.
     *
     * Deliberately persists the override server-side rather than only handing the ID
     * back to JS: the Forms tab has one Save button for the whole screen, so a user who
     * creates a database and then navigates away would otherwise be left with an orphan
     * database in Notion and no routing pointing at it.
     *
     * Never touches OPTION_DATABASE_ID — unlike ajaxCreateDatabase, a per-form database
     * must not become the site-wide default.
     */
    public function enqueueAdminAssets(string $hook): void
    {
        if (! $this->ctx->ownsHook($hook)) {
            return;
        }

        $pluginRoot = dirname(__DIR__);
        $pluginUrl  = plugin_dir_url($pluginRoot . '/gather-grove-notion-sync.php');

        // Tier 3 of the cascade plus core's component layer — the tokens, the
        // WP-chrome sweep, and cards/badges/banners/empty-state, each a handle
        // resolved through whichever vendored core won arbitration.
        //
        // ⚠ These used to be two hand-copied files in this repo, and both had
        // drifted from the core vendored beside them. See Admin\Assets.
        $componentHandles = Admin\Assets::register();

        $relative = 'assets/admin/css/notion-sync-admin.css';
        wp_enqueue_style(
            'gather-grove-notion-sync-admin',
            $pluginUrl . $relative,
            $componentHandles,
            self::assetVersion($pluginRoot, $relative)
        );

        // Cascade order matters: stylesheet defines --gg-* as
        // var(--e-global-*, fallback) → ElementorGlobals fills the
        // --e-global-* values from the active kit (tier 2) → StyleBridge
        // emits --gg-* studio overrides last (tier 1, wins by source order).
        // Each block is only emitted when it has something to say so empty
        // <style> blocks don't pile up.
        $elementor = ElementorGlobals::inline_css();
        if ($elementor !== '') {
            wp_add_inline_style('gather-grove-notion-sync-admin', wp_strip_all_tags($elementor));
        }
        $studio = ( new StyleBridge() )->inline_css();
        if ($studio !== '') {
            wp_add_inline_style('gather-grove-notion-sync-admin', wp_strip_all_tags($studio));
        }

        // Brand colours come through as inline CSS variables above (no external
        // request). We deliberately do NOT load the kit's webfont from Google's
        // CDN — that would send admin IPs to a third party (a WordPress.org
        // guideline + privacy concern). Headings fall back to the system font
        // here; when a sibling Gather Grove plugin (or the unified admin shell)
        // loads the brand fonts admin-wide, this page inherits them for free.

        // Page behaviour. Every tab's script lives in one file; each block
        // guards on its own DOM anchors, so the tabs it doesn't apply to are
        // a no-op. Nonces are minted here rather than inside the renderers
        // because a nonce is per-user-session, not per-markup-block.
        $adminJsRel = 'assets/admin/js/notion-sync-admin.js';
        wp_enqueue_script(
            'gather-grove-notion-sync-admin',
            $pluginUrl . $adminJsRel,
            ['wp-i18n'],
            self::assetVersion($pluginRoot, $adminJsRel),
            true
        );
        // Both scripts speak to the user (status text, confirms, error lines),
        // so they need the domain on the JS side too. Without
        // wp_set_script_translations() a wp.i18n.__() call silently returns
        // English — the same invisible failure §8 describes for PHP.
        wp_set_script_translations('gather-grove-notion-sync-admin', 'gather-grove-notion-sync', $pluginRoot . '/languages');
        wp_localize_script('gather-grove-notion-sync-admin', 'gatherGroveNotionSyncAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonces'  => [
                'createDb'  => wp_create_nonce('gather_grove_notion_sync_create_db'),
                'testRow'   => wp_create_nonce('gather_grove_notion_sync_test_row'),
                'retry'     => wp_create_nonce('gather_grove_notion_sync_retry'),
                'log'       => wp_create_nonce('gather_grove_notion_sync_log'),
                'backfill'  => wp_create_nonce('gather_grove_notion_sync_backfill'),
            ],
        ]);

        $sourcesJsRel = 'assets/admin/js/notion-sync-sources.js';
        wp_enqueue_script(
            'gather-grove-notion-sync-sources',
            $pluginUrl . $sourcesJsRel,
            ['wp-i18n'],
            self::assetVersion($pluginRoot, $sourcesJsRel),
            true
        );
        wp_set_script_translations('gather-grove-notion-sync-sources', 'gather-grove-notion-sync', $pluginRoot . '/languages');
        wp_localize_script('gather-grove-notion-sync-sources', 'gatherGroveNotionSyncSources', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'actions' => Integrations\SourcesScreen::ajaxActions(),
        ]);
    }

    /**
     * Filter callback for `admin_body_class`. Appends `gg-admin` whenever
     * the current screen is the Notion Sync settings page.
     *
     * Scopes core's WP-admin chrome sweep (`admin-chrome.css`, enqueued by
     * {@see Admin\Assets} from the winning vendored core per
     * `ecosystem-conventions.md` §7) to this plugin's admin screen only. WP's Settings → Reading / Writing
     * and other plugin admin pages stay WP-default. Class name is
     * intentionally generic (`gg-admin`, not plugin-prefixed) — that's
     * the cross-plugin convention.
     */
    public function filterAdminBodyClass(string $classes): string
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (! $screen) {
            return $classes;
        }

        $screenId = (string) ($screen->id ?? '');
        if ($this->ctx->ownsScreen($screenId)) {
            return trim($classes . ' gg-admin');
        }

        return $classes;
    }

    public function registerSettings(): void
    {
        register_setting(self::OPTION_GROUP, Plugin::OPTION_TOKEN, [
            'type' => 'string', 'sanitize_callback' => [$this, 'sanitizeToken'], 'default' => '',
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_DATABASE_ID, [
            'type' => 'string', 'sanitize_callback' => [$this, 'sanitizeDatabaseId'], 'default' => '',
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_FORM_MODE, [
            'type' => 'string', 'sanitize_callback' => [$this, 'sanitizeMode'], 'default' => Plugin::FORM_MODE_ALL,
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_SELECTED_FORMS, [
            'type' => 'array', 'sanitize_callback' => [$this, 'sanitizeSelectedForms'], 'default' => [],
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_MANUAL_FORM_IDS, [
            'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field', 'default' => '',
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_SHARED_FIELDS, [
            'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field', 'default' => Plugin::DEFAULT_SHARED_FIELDS,
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_DEDUP_ENABLED, [
            'type' => 'boolean', 'sanitize_callback' => [$this, 'sanitizeBool'], 'default' => false,
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_DEDUP_KEY, [
            'type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => Plugin::DEFAULT_DEDUP_KEY,
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_FORM_DATABASE_OVERRIDES, [
            'type' => 'array', 'sanitize_callback' => [$this, 'sanitizeOverrides'], 'default' => [],
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_COLUMN_RENAMES, [
            'type' => 'array', 'sanitize_callback' => [$this, 'sanitizeColumnRenames'], 'default' => [],
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_COLUMN_RENAMES_PER_DB, [
            'type' => 'array', 'sanitize_callback' => [$this, 'sanitizeColumnRenamesPerDb'], 'default' => [],
        ]);
        register_setting(self::OPTION_GROUP, Plugin::OPTION_FORM_FIELD_OVERRIDES, [
            'type' => 'array', 'sanitize_callback' => [$this->formsScreen, 'sanitizeFormFieldOverrides'], 'default' => [],
        ]);
    }

    /**
     * Sanitises per-form, per-field override submissions. Three properties
     * per field — column_name (string), column_type (whitelist), scope
     * (whitelist) — any of which may be unset or empty to mean "no override
     * for this aspect; fall through to default behaviour".
     *
     * MERGE BEHAVIOUR: submitted form-id keys overwrite their stored
     * counterparts; form-ids that are NOT in the submission keep their
     * existing overrides. This lets the Forms tab submit only the
     * currently-edited form without wiping other forms' configuration.
     *
     * @param mixed $value
     * @return array<string, array<string, array{column_name?:string, column_type?:string, scope?:string}>>
     */
    public function sanitizeColumnRenamesPerDb(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $databaseId => $body) {
            $databaseId = DatabaseRouter::sanitizeId((string) $databaseId);
            if ($databaseId === '') {
                continue;
            }
            $map = is_string($body) ? $this->sanitizeRenameMap(ColumnRenamer::parseTextarea($body)) : [];
            if ($map !== []) {
                $out[$databaseId] = $map;
            }
        }
        return $out;
    }

    /**
     * @return array<string,string>
     */
    public function sanitizeColumnRenames(mixed $value): array
    {
        if (is_string($value)) {
            return $this->sanitizeRenameMap(ColumnRenamer::parseTextarea($value));
        }
        if (is_array($value)) {
            return $this->sanitizeRenameMap($value);
        }
        return [];
    }

    /**
     * Sanitize both sides of an old-name => new-name column map; drops
     * empty and no-op pairs.
     *
     * @param array<mixed,mixed> $map
     * @return array<string,string>
     */
    private function sanitizeRenameMap(array $map): array
    {
        $out = [];
        foreach ($map as $old => $new) {
            $old = sanitize_text_field((string) $old);
            $new = sanitize_text_field((string) $new);
            if ($old !== '' && $new !== '' && $old !== $new) {
                $out[$old] = $new;
            }
        }
        return $out;
    }

    /**
     * @return array<string,string>
     */
    public function sanitizeOverrides(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $formId => $dbId) {
            $formId = sanitize_text_field((string) $formId);
            $dbId   = DatabaseRouter::sanitizeId(sanitize_text_field((string) $dbId));
            if ($formId !== '' && $dbId !== '') {
                $out[$formId] = $dbId;
            }
        }
        return $out;
    }

    public function sanitizeDatabaseId(mixed $value): string
    {
        return DatabaseRouter::sanitizeId(sanitize_text_field((string) $value));
    }

    public function sanitizeBool(mixed $value): bool
    {
        return in_array((string) $value, ['1', 'true', 'on', 'yes'], true);
    }

    /**
     * Token sanitize: empty submit preserves the existing stored value (so leaving
     * the password field blank doesn't wipe the saved token); a new value is
     * encrypted before storage; an already-encrypted value is left as-is.
     */
    public function sanitizeToken(mixed $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return $this->tokenStore->getRaw();
        }
        if (str_starts_with($value, 'enc:v1:')) {
            return $value;
        }
        return $this->tokenStore->encryptForStorage($value);
    }

    public function sanitizeMode(mixed $value): string
    {
        return ((string) $value) === Plugin::FORM_MODE_SELECTED
            ? Plugin::FORM_MODE_SELECTED
            : Plugin::FORM_MODE_ALL;
    }

    /**
     * @return list<string>
     */
    public function sanitizeSelectedForms(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $clean = array_map('sanitize_text_field', $value);
        return array_values(array_filter($clean, static fn(string $v): bool => $v !== ''));
    }

    /** The inline brand-mark SVG's allow-list — wp_kses() with it is the escaping at the echo. */
    private const BRAND_MARK_SVG = [
        'svg'    => ['xmlns' => [], 'viewbox' => [], 'width' => [], 'height' => [], 'focusable' => []],
        'circle' => ['cx' => [], 'cy' => [], 'r' => [], 'fill' => []],
        'path'   => ['d' => [], 'fill' => [], 'opacity' => []],
    ];

    private function renderBrandMark(): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" width="22" height="22" focusable="false">'
            . '<circle cx="5.5" cy="6.5" r="2.5" fill="currentColor"/>'
            . '<path d="M1 14 Q1 11 5.5 11 Q10 11 10 14 Z" fill="currentColor"/>'
            . '<circle cx="10" cy="5.5" r="2.8" fill="currentColor"/>'
            . '<path d="M5 13 Q5 9.5 10 9.5 Q15 9.5 15 13 Z" fill="currentColor"/>'
            . '<circle cx="14.5" cy="6.5" r="2.5" fill="currentColor"/>'
            . '<path d="M10 14 Q10 11 14.5 11 Q19 11 19 14 Z" fill="currentColor"/>'
            . '<path d="M10 13 Q10 16 8.5 16.5 Q7 16 8.5 14.5 Q9 14 10 13 Z" fill="currentColor"/>'
            . '<path d="M10 13 Q10 16 11.5 16.5 Q13 16 11.5 14.5 Q11 14 10 13 Z" fill="currentColor" opacity="0.4"/>'
            . '</svg>';
    }


    /**
     * Generates a realistic test payload using the actual field definitions
     * of a real form (instead of the generic 3-field payload). Used by the
     * Diagnostics tab's per-form test runner so users can verify their
     * overrides + dedup with one click. Returns null if the form has no
     * cached field definitions.
     *
     * @return array{
     *   formId:string, formName:string, fields:list<array{id:string,title:string,type:string,value:string,multiple?:bool}>,
     *   sourceUrl:string, submittedAt:int, source:string, submissionId:null
     * }|null
     */
    public function maybeShowNotice(): void
    {
        // Read-only routing: these query args only pick which notice to show
        // after a redirect. Nothing is written, so no nonce is involved.
        if (!isset($_GET['page']) || sanitize_key((string) wp_unslash($_GET['page'])) !== $this->ctx->pageSlug) {
            return;
        }
        if (!isset($_GET['gather_grove_notion_sync_msg'])) {
            return;
        }
        $msg = sanitize_key((string) wp_unslash($_GET['gather_grove_notion_sync_msg']));
        if ($msg === 'sync_failed') {
            $this->notice('error', __('Could not connect to Notion. Check your error log for details.', 'gather-grove-notion-sync'));
        } elseif ($msg === 'sync_ok') {
            $count = isset($_GET['props']) ? (int) $_GET['props'] : 0;
            $this->notice('success', sprintf(
                /* translators: %s: number of existing Notion properties (columns) found. */
                _n(
                    'Connected to Notion. Found %s existing property in the database.',
                    'Connected to Notion. Found %s existing properties in the database.',
                    $count,
                    'gather-grove-notion-sync'
                ),
                number_format_i18n($count)
            ));
        } elseif ($msg === 'rescan_ok') {
            $count = isset($_GET['found']) ? (int) $_GET['found'] : 0;
            $this->notice('success', sprintf(
                /* translators: %s: number of Elementor forms found by the rescan. */
                _n(
                    'Rescanned Elementor form definitions. %s form found.',
                    'Rescanned Elementor form definitions. %s forms found.',
                    $count,
                    'gather-grove-notion-sync'
                ),
                number_format_i18n($count)
            ));
        } elseif ($msg === 'oauth_ok') {
            $this->notice('success', __('Connected to Notion. Pick the database your submissions should land in below.', 'gather-grove-notion-sync'));
        } elseif ($msg === 'oauth_failed') {
            $err = isset($_GET['gather_grove_notion_sync_err']) ? sanitize_key((string) wp_unslash($_GET['gather_grove_notion_sync_err'])) : '';
            $this->notice('error', $this->oauthFailureMessage($err));
        } elseif ($msg === 'oauth_disconnected') {
            $this->notice('success', __('Disconnected from Notion. Your database choice and field mappings were kept.', 'gather-grove-notion-sync'));
        }
    }

    /**
     * Inline tags permitted inside a translated help string.
     *
     * This screen's prose names Notion and Elementor UI elements mid-sentence
     * (<code>•••</code> → <strong>Connections</strong>), and §8 forbids
     * splitting a sentence into translatable fragments — so the tags travel
     * inside the msgid. One allowlist filters them all rather than a wp_kses()
     * array repeated at forty call sites. A .mo file is a trust boundary like
     * any other input, so the list stays as narrow as the prose needs.
     */
    /**
     * The sentence shown when connecting to Notion failed.
     *
     * Each reason is its own whole translated sentence, chosen from a fixed set
     * keyed by the codes OAuthConnect emits. Two reasons for the table rather
     * than interpolating the code:
     *
     * - §8 forbids assembling a sentence from fragments, and a bare code like
     *   `redeem_failed` spliced into a parenthetical is not prose in any
     *   language, English included.
     * - The old form echoed whatever `?gather_grove_notion_sync_err=` carried. It was
     *   escaped, so never XSS — but the guard above only checks `?page=`, which
     *   index.php ignores, so any link could put attacker-chosen text inside an
     *   error notice on the reader's own dashboard. A closed set cannot.
     *
     * An unrecognised code (a broker that grew a new one) falls through to the
     * generic sentence, which is the same advice minus the specific cause.
     */
    private function oauthFailureMessage(string $code): string
    {
        $reasons = [
            'state_mismatch' => __('Couldn\'t connect to Notion because the request didn\'t match the one that started it. This usually means the link was opened twice or took too long. Start again from Connect to Notion.', 'gather-grove-notion-sync'),
            'no_handoff'     => __('Couldn\'t connect to Notion because it returned no authorization to complete. Try again, or use the manual token option.', 'gather-grove-notion-sync'),
            'redeem_failed'  => __('Couldn\'t connect to Notion because the authorization couldn\'t be exchanged for a token. Try again, or use the manual token option.', 'gather-grove-notion-sync'),
            'empty_token'    => __('Couldn\'t connect to Notion because it returned an empty token. Try again, or use the manual token option.', 'gather-grove-notion-sync'),
            'access_denied'  => __('Connection cancelled — Notion wasn\'t given access. Run Connect to Notion again and choose Allow, or use the manual token option.', 'gather-grove-notion-sync'),
        ];

        return $reasons[$code]
            ?? __('Couldn\'t connect to Notion. Try again, or use the manual token option.', 'gather-grove-notion-sync');
    }

    /**
     * Renders one admin notice. Exists so the six branches above each read as a
     * single translated sentence instead of a translated sentence spliced into
     * a wrapper of markup.
     */
    /**
     * Cache-busting version for one bundled asset.
     *
     * mtime while developing, the plugin version when the file cannot be
     * stat'd. This was five copies of the same three lines with three different
     * fallbacks, one of them a hardcoded '0.16.0' left behind some twenty-five
     * releases ago.
     */
    private static function assetVersion(string $pluginRoot, string $relative): string
    {
        $path  = $pluginRoot . '/' . $relative;
        $mtime = file_exists($path) ? filemtime($path) : false;

        return $mtime !== false ? (string) $mtime : GATHER_GROVE_NOTION_SYNC_VERSION;
    }

    private function notice(string $type, string $message): void
    {
        // ⚠ Core's banner, not WordPress's `notice notice-*`. Two reasons: the
        // WP one is not brand-themed, so it read as somebody else's chrome in
        // the middle of this screen; and it carries no ARIA role, so a screen
        // reader was told nothing when one appeared.
        Ui::banner($message, $type);
    }

    /**
     * Tab slugs. Kept as a constant because activeTab() uses it purely to
     * validate `?tab=` — a validity check must not depend on a loaded
     * textdomain. Display labels come from tabs() instead; see
     * Plugin::notionTypeLabels() for the same split and the reason for it.
     */
    private const TABS = [
        'general'  => 'Setup',
        'sources'  => 'Sources',
        'forms'    => 'Forms',
        'tools'    => 'Tools',
        'activity' => 'Activity',
    ];

    /** @return array<string,string> slug => translated label */
    private function tabs(): array
    {
        return [
            'general'  => __('Setup', 'gather-grove-notion-sync'),
            'sources'  => __('Sources', 'gather-grove-notion-sync'),
            'forms'    => __('Forms', 'gather-grove-notion-sync'),
            'tools'    => __('Tools', 'gather-grove-notion-sync'),
            'activity' => __('Activity', 'gather-grove-notion-sync'),
        ];
    }

    private function activeTab(): string
    {
        // Read-only routing: `tab` only selects which tab renders.
        $raw = isset($_GET['tab']) ? sanitize_key((string) wp_unslash($_GET['tab'])) : 'general';
        return array_key_exists($raw, self::TABS) ? $raw : 'general';
    }

    public function renderPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $tab = $this->activeTab();
        ?>
        <div class="wrap gg-notion-sync-page">
            <h1 class="wp-heading-inline gg-notion-sync-page__heading">
                <span class="gg-notion-sync-page__mark" aria-hidden="true"><?php echo wp_kses($this->renderBrandMark(), self::BRAND_MARK_SVG); ?></span>
                <?php echo esc_html__('Notion Sync', 'gather-grove-notion-sync'); ?>
            </h1>
            <hr class="wp-header-end" />
            <p class="gg-notion-sync-page__lede"><?php echo esc_html__('Sync forms, WooCommerce orders, and webhooks to Notion. Auto-extends columns, merges duplicates, routes per source, backfills history.', 'gather-grove-notion-sync'); ?></p>

            <?php $this->renderOnboarding(); ?>
            <?php $this->renderConnectionBanner(); ?>

            <nav class="nav-tab-wrapper" aria-label="<?php echo esc_attr__('Notion Sync sections', 'gather-grove-notion-sync'); ?>">
                <?php foreach ($this->tabs() as $slug => $label) :
                    $classes = 'nav-tab' . ($slug === $tab ? ' nav-tab-active' : '');
                ?>
                    <a href="<?php echo esc_url($this->tabUrl($slug)); ?>" class="<?php echo esc_attr($classes); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>

            <?php
            match ($tab) {
                'sources'  => $this->sourcesScreen->render(),
                'forms'    => $this->formsScreen->render(),
                'tools'    => $this->toolsScreen->render(),
                'activity' => $this->activityScreen->render(),
                default    => $this->render(),
            };
            ?>
        </div>
        <?php
    }

    public function ajaxDismissOnboarding(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_onboarding');
        update_option(Plugin::OPTION_ONBOARDING_DISMISSED, '1');
        wp_send_json_success();
    }

    /**
     * First-run setup checklist. Auto-hides once connected + a default database
     * is set, or when the user dismisses it (e.g. public-API-only installs).
     */
    private function renderOnboarding(): void
    {
        if ((string) get_option(Plugin::OPTION_ONBOARDING_DISMISSED, '') === '1') {
            return;
        }
        $connected = $this->tokenStore->isSet() && !$this->tokenStore->isUnreadable();
        $hasDb     = $this->databaseRouter->defaultDatabaseId() !== '';
        if ($connected && $hasDb) {
            return; // fully set up — checklist has done its job
        }
        ?>
        <div class="gg-notion-sync-banner gg-notion-sync-banner--warn gg-notion-sync-onboarding"
             data-nonce="<?php echo esc_attr(wp_create_nonce('gather_grove_notion_sync_onboarding')); ?>">
            <strong><?php echo esc_html__('Finish setup to start syncing', 'gather-grove-notion-sync'); ?></strong>
            <ol class="gg-notion-sync-onboarding__steps">
                <li class="<?php echo $connected ? 'is-done' : ''; ?>"><?php echo $connected ? '✓' : '1.'; ?> <?php echo esc_html__('Connect to Notion', 'gather-grove-notion-sync'); ?></li>
                <li class="<?php echo $hasDb ? 'is-done' : ''; ?>"><?php echo $hasDb ? '✓' : '2.'; ?> <?php echo esc_html__('Pick a default database', 'gather-grove-notion-sync'); ?></li>
                <li>3. <?php
                    $this->helpLink(sprintf(
                        /* translators: 1: link to the Sources tab, already wrapped in an anchor. 2: link to the Activity tab, already wrapped in an anchor. */
                        __('Forms, orders &amp; webhooks then sync automatically — see the %1$s and %2$s tabs', 'gather-grove-notion-sync'),
                        '<a href="' . esc_url($this->tabUrl('sources')) . '">' . esc_html__('Sources', 'gather-grove-notion-sync') . '</a>',
                        '<a href="' . esc_url($this->tabUrl('activity')) . '">' . esc_html__('Activity', 'gather-grove-notion-sync') . '</a>'
                    ));
                ?></li>
            </ol>
            <p>
                <a class="button button-primary" href="<?php echo esc_url($this->tabUrl('general')); ?>"><?php echo esc_html__('Go to Setup', 'gather-grove-notion-sync'); ?></a>
                <button type="button" class="button-link gg-notion-sync-onboarding__dismiss"><?php echo esc_html__('Dismiss', 'gather-grove-notion-sync'); ?></button>
            </p>
        </div>
        <?php
    }

    public function render(): void
    {
        // A token that no longer decrypts (the wp-config.php keys changed) is
        // not a usable token: everything that needs one treats it as missing.
        $unreadable   = $this->tokenStore->isUnreadable();
        $hasToken     = $this->tokenStore->isSet() && !$unreadable;
        // ⚠ Raw on purpose — the one place the sanitize-on-read guardrail is
        // deliberately skipped. This field must echo exactly what is STORED, so
        // that a bad paste is visible to the person who pasted it rather than
        // silently tidied into something that still doesn't work.
        $databaseId   = (string) get_option(Plugin::OPTION_DATABASE_ID, '');
        $mode         = (string) get_option(Plugin::OPTION_FORM_MODE, Plugin::FORM_MODE_ALL);
        $selected     = (array) get_option(Plugin::OPTION_SELECTED_FORMS, []);
        $manualIds    = (string) get_option(Plugin::OPTION_MANUAL_FORM_IDS, '');
        $sharedFields = (string) get_option(Plugin::OPTION_SHARED_FIELDS, Plugin::DEFAULT_SHARED_FIELDS);
        $dedupEnabled = (bool) get_option(Plugin::OPTION_DEDUP_ENABLED, false);
        $dedupKey     = (string) get_option(Plugin::OPTION_DEDUP_KEY, Plugin::DEFAULT_DEDUP_KEY);
        $overrides    = $this->databaseRouter->overrides();
        $known        = $this->formRegistry->allIncludingManual();

        $this->renderConnectionCard($hasToken);
        ?>
            <form method="post" action="options.php">
                <?php settings_fields(self::OPTION_GROUP); ?>

                <?php Ui::cardOpen(__('Notion database', 'gather-grove-notion-sync'), __('Choose where submissions land. After connecting above (or pasting a manual token), use <strong>Pick from your Notion databases</strong> to select one — or paste the ID by hand.', 'gather-grove-notion-sync')); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="notion-db"><?php echo esc_html__('Default Notion Database ID', 'gather-grove-notion-sync'); ?></label></th>
                        <td>
                            <input type="text" id="notion-db" name="<?php echo esc_attr(Plugin::OPTION_DATABASE_ID); ?>" value="<?php echo esc_attr($databaseId); ?>" class="regular-text" />
                            <button type="button" class="button" id="ns-db-picker-btn"<?php echo $hasToken ? '' : ' disabled'; ?>><?php echo esc_html__('Pick from your Notion databases', 'gather-grove-notion-sync'); ?></button>
                            <div id="ns-db-picker-results" style="margin-top:10px;"></div>
                            <p class="description"><?php $this->help(__('The 32-character ID from the database URL (the part before <code>?v=</code>). Forms without a per-form override (set below in <strong>Form Selection</strong>) land here. Don\'t have one? Use <strong>Create a Notion database</strong> below.', 'gather-grove-notion-sync')); ?></p>
                        </td>
                    </tr>
                </table>

                <details class="gg-notion-sync-manual-token"<?php echo (!$this->oauthConnect->isConnected() && $hasToken) ? ' open' : ''; ?> style="margin-top:8px;">
                    <summary style="cursor:pointer;font-weight:600;"><?php echo esc_html__('Connect manually instead (advanced / self-hosted)', 'gather-grove-notion-sync'); ?></summary>
                    <p class="gg-card__help" style="margin-top:10px;"><?php $this->help(__('For self-hosters or anyone using their own Notion <em>internal</em> integration: invite the integration to your database first (open the database as a full page → <code>•••</code> menu → Connections → add your integration), then paste its token here.', 'gather-grove-notion-sync')); ?></p>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="notion-token"><?php echo esc_html__('Notion Integration Token', 'gather-grove-notion-sync'); ?></label></th>
                            <td>
                                <input type="password" id="notion-token" name="<?php echo esc_attr(Plugin::OPTION_TOKEN); ?>" value="" placeholder="<?php echo esc_attr($hasToken ? __('Token is saved — enter a new value to replace it', 'gather-grove-notion-sync') : __('paste your Notion integration token (starts with secret_ or ntn_)', 'gather-grove-notion-sync')); ?>" class="regular-text" autocomplete="new-password" />
                                <p class="description">
                                    <?php if ($unreadable) : ?>
                                        <?php $this->help(__('⚠ A token is saved, but this site can no longer read it: the security keys in <code>wp-config.php</code> changed. Paste the token again, or connect above.', 'gather-grove-notion-sync')); ?>
                                    <?php elseif ($hasToken) : ?>
                                        <?php if ($this->tokenStore->isPlaintext()) : ?>
                                            <?php $this->help(__('⚠ A token is saved, but it could not be encrypted on this server and is stored as readable text. Anyone who can read your database can read it. Ask your host whether OpenSSL supports AES-256-GCM, then save the token again. Leave blank to keep it, enter a new value to replace it, or use <strong>Disconnect</strong> above to remove it.', 'gather-grove-notion-sync')); ?>
                                        <?php else : ?>
                                            <?php $this->help(__('🔒 A token is saved (encrypted at rest using AES-256-GCM with a key derived from your <code>AUTH_KEY</code>). Leave blank to keep it, enter a new value to replace it, or use <strong>Disconnect</strong> above to remove it.', 'gather-grove-notion-sync')); ?>
                                        <?php endif; ?>
                                    <?php else : ?>
                                        <?php $this->help(__('Stored encrypted at rest using AES-256-GCM with a key derived from your <code>AUTH_KEY</code>.', 'gather-grove-notion-sync')); ?>
                                    <?php endif; ?>
                                </p>
                            </td>
                        </tr>
                    </table>
                </details>
                <?php Ui::cardClose(); ?>

                <?php Ui::cardOpen(__('Create a Notion database', 'gather-grove-notion-sync'), '', '', __('(optional)', 'gather-grove-notion-sync')); ?>
                <?php $this->renderCreateDatabaseSection($hasToken); ?>
                <?php Ui::cardClose(); ?>

                <?php Ui::cardOpen(__('Form selection', 'gather-grove-notion-sync'), __('Elementor auto-generates form IDs like <code>7a8b3c1d</code>. To make them readable, edit the form in Elementor, click the form widget, then go to <strong>Content → Form ID</strong> (or <strong>Advanced → CSS ID</strong> in older versions) and set something like <code>contact-main</code>. Forms appear below the first time they submit.', 'gather-grove-notion-sync')); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php echo esc_html__('Sync mode', 'gather-grove-notion-sync'); ?></th>
                        <td>
                            <fieldset>
                                <label>
                                    <input type="radio" name="<?php echo esc_attr(Plugin::OPTION_FORM_MODE); ?>" value="<?php echo esc_attr(Plugin::FORM_MODE_ALL); ?>" <?php checked($mode, Plugin::FORM_MODE_ALL); ?> />
                                    <?php echo esc_html__('All forms on this site', 'gather-grove-notion-sync'); ?>
                                </label><br />
                                <label>
                                    <input type="radio" name="<?php echo esc_attr(Plugin::OPTION_FORM_MODE); ?>" value="<?php echo esc_attr(Plugin::FORM_MODE_SELECTED); ?>" <?php checked($mode, Plugin::FORM_MODE_SELECTED); ?> />
                                    <?php echo esc_html__('Only the selected forms below', 'gather-grove-notion-sync'); ?>
                                </label>
                            </fieldset>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Discovered forms', 'gather-grove-notion-sync'); ?></th>
                        <td>
                            <?php if ($known === []) : ?>
                                <?php Ui::emptyState(
                                    __('No forms seen yet', 'gather-grove-notion-sync'),
                                    __('Submit each form once and refresh this page, and it will appear here — or add its ID under <strong>Additional form IDs</strong> below and save, which lists it straight away.', 'gather-grove-notion-sync'),
                                    '',
                                    true
                                ); ?>
                            <?php else : ?>
                                <p class="description" style="margin:0 0 8px;"><?php $this->help(__('Tick a form to include it when sync mode is "Only selected forms." The optional <strong>Database override</strong> field next to each form sends that form\'s submissions to a different Notion database than the default above. Leave blank to use the default.', 'gather-grove-notion-sync')); ?></p>
                                <div style="margin:0 0 12px;padding:10px;border:1px solid #dcdcde;border-radius:3px;background:#fff;">
                                    <p class="description" style="margin:0 0 6px;"><?php $this->help(__('<strong>Give a form its own database.</strong> Pick a parent page once, then hit <em>Create database</em> on any form below — it creates the database in Notion, names it after the form, and fills in that form\'s override for you. The integration must already be added to the parent page (<code>•••</code> → <strong>Connections</strong>).', 'gather-grove-notion-sync')); ?></p>
                                    <input type="text" id="ns-form-page-search" placeholder="<?php echo esc_attr__('Search parent page by title (blank = recent)', 'gather-grove-notion-sync'); ?>" class="regular-text" style="max-width:320px;" />
                                    <button type="button" class="button" id="ns-form-page-search-btn"><?php echo esc_html__('Search', 'gather-grove-notion-sync'); ?></button>
                                    <div id="ns-form-page-results" style="margin-top:8px;"></div>
                                </div>
                                <fieldset>
                                    <?php foreach ($known as $id => $info) :
                                        $idStr    = (string) $id;
                                        $override = (string) ($overrides[$idStr] ?? '');
                                        $pending  = (bool) ($info['pending'] ?? false);
                                    ?>
                                        <div style="margin-bottom:10px;padding:8px 10px;border:1px solid #e1e1e1;border-radius:3px;background:#fafafa;">
                                            <label style="display:block;">
                                                <input type="checkbox" name="<?php echo esc_attr(Plugin::OPTION_SELECTED_FORMS); ?>[]" value="<?php echo esc_attr($idStr); ?>" <?php checked(in_array($idStr, array_map('strval', $selected), true)); ?> />
                                                <strong><?php echo esc_html((string) $info['name']); ?></strong>
                                                <code><?php echo esc_html($idStr); ?></code>
                                                <?php if ($pending) : ?>
                                                    <span class="description"><?php echo esc_html__('added by hand — no submission seen yet', 'gather-grove-notion-sync'); ?></span>
                                                <?php else : ?>
                                                    <span class="description"><?php
                                                        printf(
                                                            /* translators: %s: human-readable time difference, e.g. "2 hours". */
                                                            esc_html__('last submission %s ago', 'gather-grove-notion-sync'),
                                                            esc_html(human_time_diff((int) $info['last_seen']))
                                                        );
                                                    ?></span>
                                                <?php endif; ?>
                                            </label>
                                            <div style="margin-top:6px;margin-left:24px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                                                <label for="ns-override-<?php echo esc_attr($idStr); ?>" style="font-weight:normal;color:#555;"><?php echo esc_html__('Database override:', 'gather-grove-notion-sync'); ?></label>
                                                <input type="text"
                                                       id="ns-override-<?php echo esc_attr($idStr); ?>"
                                                       name="<?php echo esc_attr(Plugin::OPTION_FORM_DATABASE_OVERRIDES); ?>[<?php echo esc_attr($idStr); ?>]"
                                                       value="<?php echo esc_attr($override); ?>"
                                                       placeholder="<?php echo esc_attr__('leave blank to use default', 'gather-grove-notion-sync'); ?>"
                                                       class="code"
                                                       style="width:340px;font-size:12px;" />
                                                <button type="button"
                                                        class="button ns-create-form-db"
                                                        data-form-id="<?php echo esc_attr($idStr); ?>"
                                                        data-form-name="<?php echo esc_attr((string) $info['name']); ?>"
                                                        disabled><?php echo esc_html__('Create database', 'gather-grove-notion-sync'); ?></button>
                                                <span class="ns-create-form-db-status description" data-for="<?php echo esc_attr($idStr); ?>"></span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </fieldset>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="manual-ids"><?php echo esc_html__('Additional form IDs', 'gather-grove-notion-sync'); ?></label></th>
                        <td>
                            <textarea id="manual-ids" name="<?php echo esc_attr(Plugin::OPTION_MANUAL_FORM_IDS); ?>" rows="3" class="large-text code"><?php echo esc_textarea($manualIds); ?></textarea>
                            <p class="description"><?php echo esc_html__('One form ID per line. Useful for forms that haven\'t submitted yet but should be enabled.', 'gather-grove-notion-sync'); ?></p>
                        </td>
                    </tr>
                </table>

                <?php Ui::cardClose(); ?>

                <?php Ui::cardOpen(__('Shared fields', 'gather-grove-notion-sync'), __('Fields with these names share a single column in Notion across all forms — useful for identity fields like <code>Email</code> so the same person\'s submissions group together. Other fields are prefixed with the form name (e.g. <code>Contact: Subject</code>) to avoid collisions.', 'gather-grove-notion-sync')); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="shared-fields"><?php echo esc_html__('Shared field names', 'gather-grove-notion-sync'); ?></label></th>
                        <td>
                            <textarea id="shared-fields" name="<?php echo esc_attr(Plugin::OPTION_SHARED_FIELDS); ?>" rows="8" class="large-text code"><?php echo esc_textarea($sharedFields); ?></textarea>
                            <p class="description"><?php
                                // The four system column names are Notion DATA, not UI: they are
                                // the literal column titles the plugin writes. They stay in
                                // English inside the sentence via placeholders so a translation
                                // can never rename a live column out from under a site.
                                $this->help(sprintf(
                                    /* translators: 1-4: system column names, kept untranslated because they are the literal Notion column titles. */
                                    __('One per line. Matching is case-insensitive; the casing here becomes the column name in Notion. Don\'t include the system column names: %1$s, %2$s, %3$s, %4$s.', 'gather-grove-notion-sync'),
                                    '<code>' . esc_html(Plugin::SYS_FORM_NAME) . '</code>',
                                    '<code>' . esc_html(Plugin::SYS_FORM_ID) . '</code>',
                                    '<code>' . esc_html(Plugin::SYS_SUBMITTED_AT) . '</code>',
                                    '<code>' . esc_html(Plugin::SYS_SOURCE_URL) . '</code>'
                                ));
                            ?></p>
                        </td>
                    </tr>
                </table>

                <?php Ui::cardClose(); ?>

                <?php Ui::cardOpen(__('Column rename map', 'gather-grove-notion-sync'), __('Translate plugin-computed column names to renamed columns in Notion. After you rename a column in Notion (e.g. <code>Contact: Subject</code> → <code>Topic</code>), add an entry here so the plugin keeps writing to <strong>Topic</strong>. Renames are retroactive — Notion preserves existing data.', 'gather-grove-notion-sync')); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="ns-column-renames"><?php echo esc_html__('Renames', 'gather-grove-notion-sync'); ?></label></th>
                        <td>
                            <textarea id="ns-column-renames" name="<?php echo esc_attr(Plugin::OPTION_COLUMN_RENAMES); ?>" rows="6" class="large-text code" placeholder="<?php echo esc_attr__('Contact: Subject -> Topic
Contact: Message -> Body
Submitted At -> Received', 'gather-grove-notion-sync'); ?>"><?php echo esc_textarea(ColumnRenamer::formatTextarea($this->columnRenamer->getMap())); ?></textarea>
                            <p class="description"><?php $this->help(__('One rename per line. Format: <code>Old Name -&gt; New Name</code>. Names are case-sensitive. Applies to every database the plugin writes to.', 'gather-grove-notion-sync')); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('Current columns in Notion', 'gather-grove-notion-sync'); ?></th>
                        <td>
                            <?php $this->renderCurrentColumns(); ?>
                        </td>
                    </tr>
                </table>

                <?php Ui::cardClose(); ?>

                <?php $this->renderPerDatabaseRenames(); ?>

                <?php Ui::cardOpen(__('Deduplication', 'gather-grove-notion-sync'), __('When enabled, submissions whose value in the chosen column matches an existing row will <strong>update that row</strong> instead of creating a new one, and append a fresh entry to the page body. The page title is preserved on update so the original "first contact" stays visible.', 'gather-grove-notion-sync')); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php echo esc_html__('Dedup mode', 'gather-grove-notion-sync'); ?></th>
                        <td>
                            <input type="hidden" name="<?php echo esc_attr(Plugin::OPTION_DEDUP_ENABLED); ?>" value="0" />
                            <label>
                                <input type="checkbox" name="<?php echo esc_attr(Plugin::OPTION_DEDUP_ENABLED); ?>" value="1" <?php checked($dedupEnabled); ?> />
                                <?php echo esc_html__('Merge submissions that share a value in the column below', 'gather-grove-notion-sync'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="dedup-key"><?php echo esc_html__('Match on column', 'gather-grove-notion-sync'); ?></label></th>
                        <td>
                            <input type="text" id="dedup-key" name="<?php echo esc_attr(Plugin::OPTION_DEDUP_KEY); ?>" value="<?php echo esc_attr($dedupKey); ?>" class="regular-text" />
                            <p class="description"><?php $this->help(sprintf(
                                /* translators: %s: the default dedup column name, a literal Notion column title. */
                                __('Notion column name to match against (case-sensitive). Default: %s. Should be one of your shared fields above — otherwise the column will only ever be populated by one form, and dedup won\'t find matches across forms. If the value is missing in a submission, that submission falls through to creating a new row.', 'gather-grove-notion-sync'),
                                '<code>' . esc_html(Plugin::DEFAULT_DEDUP_KEY) . '</code>'
                            )); ?></p>
                        </td>
                    </tr>
                </table>

                <?php Ui::cardClose(); ?>

                <?php submit_button(__('Save settings', 'gather-grove-notion-sync')); ?>
            </form>
        <?php
    }

    private function renderConnectionCard(bool $hasToken): void
    {
        $connected = $this->oauthConnect->isConnected();
        $workspace = $this->oauthConnect->workspace();
        $postUrl   = admin_url('admin-post.php');
        ?>
        <?php Ui::cardOpen(__('Connection', 'gather-grove-notion-sync')); ?>
            <?php if ($connected && $workspace !== null) : ?>
                <p class="gg-card__help" style="margin-bottom:12px;">
                    <?php Ui::badge(__('Connected', 'gather-grove-notion-sync'), 'success'); ?>
                    <?php $this->help(sprintf(
                        /* translators: %s: the Notion workspace name, wrapped in <strong>. */
                        __('Connected to Notion workspace %s', 'gather-grove-notion-sync'),
                        '<strong>' . esc_html($workspace['name']) . '</strong>'
                    )); ?>
                    <?php if ($workspace['connected_at'] > 0) : ?>
                        <span class="description">· <?php printf(
                            /* translators: %s: human-readable time difference, e.g. "3 days". */
                            esc_html__('since %s ago', 'gather-grove-notion-sync'),
                            esc_html(human_time_diff($workspace['connected_at']))
                        ); ?></span>
                    <?php endif; ?>
                </p>
                <form method="post" action="<?php echo esc_url($postUrl); ?>">
                    <?php wp_nonce_field(OAuthConnect::ACTION_DISCONNECT); ?>
                    <input type="hidden" name="action" value="<?php echo esc_attr(OAuthConnect::ACTION_DISCONNECT); ?>" />
                    <button type="submit" class="button"><?php echo esc_html__('Disconnect', 'gather-grove-notion-sync'); ?></button>
                    <span class="description" style="margin-left:8px;"><?php echo esc_html__('Removes the stored token. Your database choice and field mappings are kept.', 'gather-grove-notion-sync'); ?></span>
                </form>
            <?php else : ?>
                <?php if ($this->tokenStore->isUnreadable()) : ?>
                    <p class="gg-card__help" style="margin-bottom:12px;">
                        <?php Ui::badge(__('Needs reconnecting', 'gather-grove-notion-sync'), 'warning'); ?>
                        <?php $this->help(__('A Notion connection is saved, but this site can no longer read it, because the security keys in <code>wp-config.php</code> changed (this happens when a site moves to a new host). Nothing is reaching Notion. Connect again below, or copy the old keys back into <code>wp-config.php</code>.', 'gather-grove-notion-sync')); ?>
                    </p>
                <?php endif; ?>
                <p class="gg-card__help" style="margin-bottom:12px;"><?php echo esc_html__('One click connects this site to your Notion workspace — no token copying, no manual database IDs. Notion\'s consent screen lets you choose exactly which pages and databases to grant access to.', 'gather-grove-notion-sync'); ?></p>
                <form method="post" action="<?php echo esc_url($postUrl); ?>">
                    <?php wp_nonce_field(OAuthConnect::ACTION_START); ?>
                    <input type="hidden" name="action" value="<?php echo esc_attr(OAuthConnect::ACTION_START); ?>" />
                    <button type="submit" class="button button-primary button-hero"><?php echo esc_html__('Connect to Notion', 'gather-grove-notion-sync'); ?></button>
                    <?php if ($hasToken) : ?>
                        <span class="description" style="margin-left:8px;"><?php echo esc_html__('A manual token is currently saved — connecting via OAuth will replace it.', 'gather-grove-notion-sync'); ?></span>
                    <?php endif; ?>
                </form>
                <?php if ($this->tokenStore->isSet()) : ?>
                    <?php
                    // A pasted token used to have no way out: a blank field keeps
                    // it, and Disconnect was only offered to one-click
                    // connections. Same handler, nonce and capability check.
                    ?>
                    <form method="post" action="<?php echo esc_url($postUrl); ?>" style="margin-top:12px;">
                        <?php wp_nonce_field(OAuthConnect::ACTION_DISCONNECT); ?>
                        <input type="hidden" name="action" value="<?php echo esc_attr(OAuthConnect::ACTION_DISCONNECT); ?>" />
                        <button type="submit" class="button"><?php echo esc_html__('Disconnect', 'gather-grove-notion-sync'); ?></button>
                        <span class="description" style="margin-left:8px;"><?php echo esc_html__('Removes the stored token. Your database choice and field mappings are kept.', 'gather-grove-notion-sync'); ?></span>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        <?php Ui::cardClose(); ?>
        <?php
    }

    private function renderCreateDatabaseSection(bool $hasToken): void
    {
        if (!$hasToken) {
            printf(
                '<p class="description">%s</p>',
                esc_html__('Save a Notion integration token above first; this section will let you create a fresh database from inside the plugin.', 'gather-grove-notion-sync')
            );
            return;
        }
        ?>
        <p class="description"><?php $this->help(sprintf(
            /* translators: %s: the four system column names, already joined into a list. */
            __('Creates a new Notion database under a page you pick. The integration must already be added to that page in Notion (open the page, click <code>•••</code> → <strong>Connections</strong> → add your integration). The new database starts with the title property and the four system columns the plugin writes to (%s); other columns auto-extend as forms submit.', 'gather-grove-notion-sync'),
            esc_html(implode(
                _x(', ', 'separator between field names in a list', 'gather-grove-notion-sync'),
                [Plugin::SYS_FORM_NAME, Plugin::SYS_FORM_ID, Plugin::SYS_SUBMITTED_AT, Plugin::SYS_SOURCE_URL]
            ))
        )); ?></p>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="ns-page-search"><?php echo esc_html__('Find parent page', 'gather-grove-notion-sync'); ?></label></th>
                <td>
                    <input type="text" id="ns-page-search" placeholder="<?php echo esc_attr__('Search by title (or leave blank to list recent)', 'gather-grove-notion-sync'); ?>" class="regular-text" />
                    <button type="button" class="button" id="ns-page-search-btn"><?php echo esc_html__('Search', 'gather-grove-notion-sync'); ?></button>
                    <div id="ns-page-results" style="margin-top:10px;"></div>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="ns-new-db-title"><?php echo esc_html__('New database title', 'gather-grove-notion-sync'); ?></label></th>
                <td>
                    <input type="text" id="ns-new-db-title" value="<?php echo esc_attr_x('Form Submissions', 'default title for a newly created Notion database', 'gather-grove-notion-sync'); ?>" class="regular-text" />
                </td>
            </tr>
            <tr>
                <th scope="row"></th>
                <td>
                    <button type="button" class="button button-primary" id="ns-create-db-btn" disabled><?php echo esc_html__('Create database', 'gather-grove-notion-sync'); ?></button>
                    <span id="ns-create-db-status" style="margin-left:10px;"></span>
                    <div id="ns-create-db-result" style="margin-top:10px;"></div>
                </td>
            </tr>
        </table>
        <?php
    }

    private function renderCurrentColumns(): void
    {
        $dbs = $this->databaseRouter->databasesInUse();
        if ($dbs === []) {
            Ui::emptyState(
                __('No database configured yet', 'gather-grove-notion-sync'),
                __('Once you connect Notion and choose a database above, its columns are listed here.', 'gather-grove-notion-sync'),
                '',
                true
            );
            return;
        }
        echo '<p class="description">';
        $this->help(__('Pulled from the cached schema. If a database is missing from this list or columns look stale, run <strong>Test connection &amp; refresh schema</strong> on the <strong>Tools</strong> tab to refetch.', 'gather-grove-notion-sync'));
        echo '</p>';
        foreach ($dbs as $dbId) {
            // ⚠ cachedSchema(), not getSchema(). The "schema not cached" branch
            // below already existed and could never be reached: getSchema()
            // fetches on a miss, so this loop made one blocking Notion GET per
            // configured database while the page waited.
            $schema = $this->schemaManager->cachedSchema($dbId);
            $shortId = DatabaseRouter::shortId($dbId);
            if ($schema === null) {
                printf(
                    '<details style="margin-bottom:8px;"><summary><code>%1$s</code> — <em>%2$s</em></summary></details>',
                    esc_html($shortId),
                    esc_html__('schema not cached (run Test connection & refresh schema)', 'gather-grove-notion-sync')
                );
                continue;
            }
            $props = (array) ($schema['properties'] ?? []);
            ksort($props);
            ?>
            <details style="margin-bottom:8px;">
                <summary>
                    <code><?php echo esc_html($shortId); ?></code>
                    — <?php printf(
                        /* translators: %s: number of columns in the Notion database. */
                        esc_html(_n('%s column', '%s columns', count($props), 'gather-grove-notion-sync')),
                        esc_html(number_format_i18n(count($props)))
                    ); ?>
                </summary>
                <ul style="margin:6px 0 0 20px;font-size:12px;line-height:1.6;column-count:2;column-gap:24px;">
                    <?php foreach ($props as $name => $type) : ?>
                        <li><code><?php echo esc_html((string) $name); ?></code> <span class="description">(<?php echo esc_html((string) $type); ?>)</span></li>
                    <?php endforeach; ?>
                </ul>
            </details>
            <?php
        }
    }

    private function renderConnectionBanner(): void
    {
        $test = (array) get_option(Plugin::OPTION_LAST_CONNECTION_TEST, []);
        if ($test === []) {
            Ui::banner(
                __('Connection has not been tested yet. Save your credentials, then run <strong>Test connection &amp; refresh schema</strong> on the <strong>Tools</strong> tab.', 'gather-grove-notion-sync'),
                'info'
            );
            return;
        }
        $ok        = (bool) ($test['ok'] ?? false);
        $testedAt  = (int) ($test['tested_at'] ?? 0);
        $message   = (string) ($test['message'] ?? '');
        $databases = (array) ($test['databases'] ?? []);
        $relative  = $testedAt > 0
            ? sprintf(
                /* translators: %s: human-readable time difference, e.g. "5 minutes". */
                __('%s ago', 'gather-grove-notion-sync'),
                human_time_diff($testedAt)
            )
            : __('just now', 'gather-grove-notion-sync');

        $headline = $ok
            ? __('Connected to Notion.', 'gather-grove-notion-sync')
            : __('Connection issue.', 'gather-grove-notion-sync');

        $body = sprintf(
            /* translators: %s: when the connection was last checked, e.g. "5 minutes ago". */
            __('Last checked %s.', 'gather-grove-notion-sync'),
            $relative
        );

        if ($message !== '') {
            $body .= ' ' . $message;
        }

        // Per-database detail, built as already-escaped markup because banner()
        // takes one sentence plus an optional block.
        $detail = '';
        if (count($databases) > 1) {
            $items = '';
            foreach ($databases as $dbId => $info) {
                $dbOk = (bool) ($info['ok'] ?? false);
                $note = $dbOk
                    ? sprintf(
                        /* translators: %s: number of Notion properties (columns). */
                        _n('%s property', '%s properties', (int) ($info['props'] ?? 0), 'gather-grove-notion-sync'),
                        number_format_i18n((int) ($info['props'] ?? 0))
                    )
                    : (string) ($info['error'] ?? __('unknown error', 'gather-grove-notion-sync'));

                $items .= sprintf(
                    '<li><code>%s</code> — %s</li>',
                    esc_html(DatabaseRouter::shortId((string) $dbId)),
                    esc_html($note)
                );

                unset($dbOk);
            }
            $detail = '<ul class="gg-notion-sync-banner__list">' . $items . '</ul>';
        }

        Ui::banner($body, $ok ? 'success' : 'error', $headline, $detail);
    }

    private function renderPerDatabaseRenames(): void
    {
        $allIds = $this->databaseRouter->databasesInUse();
        if ($allIds === []) {
            return;
        }
        $perDb     = $this->columnRenamer->getPerDatabaseMap();
        $defaultId = $this->databaseRouter->defaultDatabaseId();
        $overrides = $this->databaseRouter->overrides();
        $sources   = $this->databaseRouter->sourceOverrides();
        $sourceLabels = $this->sourcesScreen->sourceLabels();
        $forms     = $this->formRegistry->all();

        // Map databaseId → human label (default DB or list of forms routed to it)
        $labels = [];
        foreach ($allIds as $id) {
            $bits = [];
            if ($id === $defaultId) {
                $bits[] = __('Default database', 'gather-grove-notion-sync');
            }
            foreach ($overrides as $formId => $dbId) {
                if (DatabaseRouter::sanitizeId($dbId) === $id) {
                    $name = (string) ($forms[$formId]['name'] ?? $formId);
                    $bits[] = sprintf(
                        /* translators: %s: the form's name. */
                        __('Form: %s', 'gather-grove-notion-sync'),
                        $name
                    );
                }
            }
            foreach ($sources as $sourceId => $dbId) {
                if (DatabaseRouter::sanitizeId($dbId) === $id) {
                    $bits[] = sprintf(
                        /* translators: %s: a source's name, e.g. "Gather Grove Booking". */
                        __('Source: %s', 'gather-grove-notion-sync'),
                        $sourceLabels[$sourceId] ?? $sourceId
                    );
                }
            }
            $labels[$id] = $bits === [] ? __('Configured database', 'gather-grove-notion-sync') : implode(' · ', $bits);
        }
        ?>
        <h3 style="margin-top:20px;"><?php echo esc_html__('Per-database overrides', 'gather-grove-notion-sync'); ?> <span style="font-weight:normal;color:#666;font-size:13px;"><?php echo esc_html__('(optional)', 'gather-grove-notion-sync'); ?></span></h3>
        <p class="description" style="margin-bottom:8px;"><?php $this->help(__('When the same plugin-computed column name should map to <strong>different</strong> Notion column names in different databases (e.g. <code>Contact: Subject</code> → <code>Topic</code> in DB A but → <code>Inquiry</code> in DB B), put a per-DB override here. Per-database overrides take precedence over the global map above for that database; otherwise the global map applies.', 'gather-grove-notion-sync')); ?></p>
        <table class="form-table" role="presentation">
            <?php foreach ($allIds as $id) :
                $body = ColumnRenamer::formatTextarea($perDb[$id] ?? []);
            ?>
                <tr>
                    <th scope="row" style="vertical-align:top;">
                        <label for="ns-rename-db-<?php echo esc_attr($id); ?>"><?php echo esc_html($labels[$id]); ?></label>
                        <br /><code style="font-size:11px;color:#666;font-weight:normal;"><?php echo esc_html($id); ?></code>
                    </th>
                    <td>
                        <textarea id="ns-rename-db-<?php echo esc_attr($id); ?>"
                                  name="<?php echo esc_attr(Plugin::OPTION_COLUMN_RENAMES_PER_DB); ?>[<?php echo esc_attr($id); ?>]"
                                  rows="4" class="large-text code"
                                  placeholder="<?php echo esc_attr__('Contact: Subject -> Topic
Submitted At -> Received in this DB', 'gather-grove-notion-sync'); ?>"><?php echo esc_textarea($body); ?></textarea>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php
    }

}
