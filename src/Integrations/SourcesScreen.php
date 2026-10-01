<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\DatabaseRouter;
use GatherGrove\NotionSync\Logger;
use GatherGrove\NotionSync\NotionClient;
use GatherGrove\NotionSync\Admin\Ui;
use GatherGrove\NotionSync\Plugin;
use GatherGrove\NotionSync\TokenStore;

/**
 * The "Sources" admin tab: one card per inbound source showing detected/enabled
 * state, synced count + last-synced, an on/off toggle, and an optional per-source
 * Notion database override — plus the incoming-webhook card (URL + secret).
 *
 * Renders inside Settings' tab shell; owns its own AJAX handlers. Auto-detected
 * form/order sources stay zero-config — this screen just makes them visible and
 * controllable.
 */
final class SourcesScreen
{
    private const NONCE   = 'gather_grove_notion_sync_sources';
    private const AJAX_TOGGLE = 'gather_grove_notion_sync_toggle_source';
    private const AJAX_ROUTE  = 'gather_grove_notion_sync_route_source';
    private const AJAX_SECRET = 'gather_grove_notion_sync_webhook_secret';

    public function __construct(
        private readonly Registry $registry,
        private readonly DatabaseRouter $router,
        private readonly Logger $logger,
        private readonly NotionClient $client,
        private readonly \GatherGrove\NotionSync\Admin\AdminContext $ctx,
    ) {
    }

    public function register(): void
    {
        add_action('wp_ajax_' . self::AJAX_TOGGLE, [$this, 'ajaxToggle']);
        add_action('wp_ajax_' . self::AJAX_ROUTE, [$this, 'ajaxRoute']);
        add_action('wp_ajax_' . self::AJAX_SECRET, [$this, 'ajaxWebhookSecret']);
    }

    /**
     * The three action names this screen's script posts to, for
     * wp_localize_script. Exposed so Settings::enqueueAdminAssets() can hand
     * them to the JS without the constants leaking into markup.
     *
     * @return array{toggle:string,route:string,secret:string}
     */
    public static function ajaxActions(): array
    {
        return [
            'toggle' => self::AJAX_TOGGLE,
            'route'  => self::AJAX_ROUTE,
            'secret' => self::AJAX_SECRET,
        ];
    }

    /* ---------------------------------------------------------------- AJAX */

    public function ajaxToggle(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer(self::NONCE);
        $id      = $this->sanitizeSourceId(isset($_POST['source']) ? sanitize_key((string) wp_unslash($_POST['source'])) : '');
        $enabled = isset($_POST['enabled']) && sanitize_key((string) wp_unslash($_POST['enabled'])) === '1';
        if ($id === '') {
            wp_send_json_error('unknown_source', 400);
        }

        $disabled = (array) get_option(Plugin::OPTION_SOURCE_DISABLED, []);
        $disabled = array_values(array_filter(array_map('strval', $disabled), static fn(string $v): bool => $v !== '' && $v !== $id));
        if (!$enabled) {
            $disabled[] = $id;
        }
        update_option(Plugin::OPTION_SOURCE_DISABLED, array_values(array_unique($disabled)));
        wp_send_json_success(['enabled' => $enabled]);
    }

    public function ajaxRoute(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer(self::NONCE);
        $id = $this->sanitizeSourceId(isset($_POST['source']) ? sanitize_key((string) wp_unslash($_POST['source'])) : '');
        $db = DatabaseRouter::sanitizeId(isset($_POST['database']) ? sanitize_text_field((string) wp_unslash($_POST['database'])) : '');
        if ($id === '') {
            wp_send_json_error('unknown_source', 400);
        }

        $map = (array) get_option(Plugin::OPTION_SOURCE_DATABASE, []);
        if ($db === '') {
            unset($map[$id]);
        } else {
            $map[$id] = $db;
        }
        update_option(Plugin::OPTION_SOURCE_DATABASE, $map);
        wp_send_json_success(['database' => $db]);
    }

    public function ajaxWebhookSecret(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer(self::NONCE);
        if (WebhookEndpoint::secretConstant() !== null) {
            wp_send_json_error('locked_by_constant', 409);
        }
        $op = isset($_POST['op']) ? sanitize_key((string) wp_unslash($_POST['op'])) : 'generate';
        if ($op === 'clear') {
            delete_option(WebhookEndpoint::OPTION_SECRET);
            wp_send_json_success(['secret' => '']);
        }
        $secret = wp_generate_password(40, false);
        // Only the hash is stored; this response is the one and only time the
        // secret itself is available, which is why the field below is readonly
        // and never repopulated on a later render.
        update_option(WebhookEndpoint::OPTION_SECRET, WebhookEndpoint::hashForStorage($secret), false);
        wp_send_json_success(['secret' => $secret]);
    }

    /**
     * Capability half of the AJAX guard; the nonce half is written in each
     * handler so the review scanners see it (`wporg-compliance-standard.md` §4).
     */
    private function requireAjaxAdmin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('forbidden', 403);
        }
    }

    /** @param string $key An already-sanitized key (`sanitize_key()` at the read). */
    private function sanitizeSourceId(string $key): string
    {
        return in_array($key, $this->registry->ids(), true) ? $key : '';
    }

    /* -------------------------------------------------------------- Render */

    /**
     * The workspace's databases, from a short-lived cache.
     *
     * Keyed by the token so switching workspaces does not read the old list, and
     * only a non-empty result is cached — a failed search should be retried on
     * the next render, not remembered for a quarter of an hour.
     *
     * @return list<array{id:string, title:string, url:string}>
     */
    private function cachedDatabases(): array
    {
        $key    = 'gather_grove_notion_sync_db_list_' . md5((new TokenStore())->getRaw());
        $cached = get_transient($key);

        if (is_array($cached)) {
            return $cached;
        }

        $databases = $this->client->searchDatabases('');

        if ($databases !== []) {
            set_transient($key, $databases, 15 * MINUTE_IN_SECONDS);
        }

        return $databases;
    }

    /**
     * Source id => its display name, for screens that name a source.
     *
     * @return array<string,string>
     */
    public function sourceLabels(): array
    {
        $out = [];
        foreach ($this->registry->status() as $row) {
            $out[$row['id']] = $row['label'];
        }
        return $out;
    }

    public function render(): void
    {
        $stats   = $this->logger->sourceStats();
        $routes  = $this->router->sourceOverrides();
        $default = $this->router->defaultDatabaseId();
        // Database list for the routing dropdowns + friendly names. Empty if not
        // connected or the API errors — callers fall back to a plain input.
        //
        // ⚠ Cached for fifteen minutes. This is a blocking Notion search on the
        // render path of a settings tab, at a 15s timeout with one in-process
        // retry — so a slow or unreachable Notion made this screen take half a
        // minute to draw, every single time it was opened. The list is a set of
        // database names; it does not change between two page loads.
        $databases = $default !== '' ? $this->cachedDatabases() : [];
        $names = [];
        foreach ($databases as $db) {
            $names[(string) $db['id']] = (string) ($db['title'] ?? $db['id']);
        }
        $defaultName = $names[$default] ?? $default;
        ?>
        <?php
        Ui::cardOpen(
            __('Sources', 'gather-grove-notion-sync'),
            __('Where your data comes from. Installed form and store plugins sync to Notion automatically — flip a source off, or send it to a different database.', 'gather-grove-notion-sync')
        );

        if ($default !== '') {
            printf(
                '<p class="gg-card__meta">%s</p>',
                sprintf(
                    /* translators: %s: name of the default Notion database, wrapped in <strong>. */
                    wp_kses(__('Default database: %s.', 'gather-grove-notion-sync'), ['strong' => []]),
                    '<strong>' . esc_html($defaultName) . '</strong>'
                )
            );
        } else {
            Ui::banner(
                __('Sources cannot sync until a default database is set. Finish setup on the Setup tab, then come back.', 'gather-grove-notion-sync'),
                'warning',
                __('No default database yet', 'gather-grove-notion-sync')
            );
        }
        ?>

            <div class="gg-notion-sync-sources" data-nonce="<?php echo esc_attr(wp_create_nonce(self::NONCE)); ?>">
                <?php
                $this->renderElementorCard($stats);
                foreach ($this->registry->status() as $source) {
                    $this->renderSourceCard($source, $stats, $routes, $databases, $defaultName);
                }
                $this->renderWebhookCard();
                ?>
            </div>
        <?php Ui::cardClose(); ?>
        <?php
    }

    /** @param array<string,array{count:int,last:?string}> $stats */
    private function renderElementorCard(array $stats): void
    {
        $available = defined('ELEMENTOR_PRO_VERSION');
        $stat      = $stats['live'] ?? ['count' => 0, 'last' => null];
        ?>
        <div class="gg-notion-sync-source">
            <div class="gg-notion-sync-source__head">
                <strong>Elementor Pro</strong>
                <?php echo wp_kses($this->badge($available, true), self::BADGE_HTML); ?>
            </div>
            <div class="gg-notion-sync-source__meta"><?php echo esc_html($this->statLine($stat)); ?></div>
            <p class="description">
                <?php printf(
                    /* translators: %s: link to the Forms tab, already wrapped in an anchor. */
                    wp_kses(__('Manage Elementor forms, per-form routing, and field mapping on the %s.', 'gather-grove-notion-sync'), ['a' => ['href' => []]]),
                    '<a href="' . esc_url(add_query_arg(['page' => $this->ctx->pageSlug, 'tab' => 'forms'], $this->ctx->baseUrl())) . '">'
                        . esc_html__('Forms tab', 'gather-grove-notion-sync') . '</a>'
                ); ?>
            </p>
        </div>
        <?php
    }

    /**
     * @param array{id:string,label:string,available:bool,enabled:bool} $source
     * @param array<string,array{count:int,last:?string}>               $stats
     * @param array<string,string>                                      $routes
     * @param list<array{id:string,title:string,url?:string}>           $databases
     */
    private function renderSourceCard(array $source, array $stats, array $routes, array $databases, string $defaultName): void
    {
        $id    = $source['id'];
        $stat  = $stats[$id] ?? ['count' => 0, 'last' => null];
        $route = $routes[$id] ?? '';
        ?>
        <div class="gg-notion-sync-source" data-source="<?php echo esc_attr($id); ?>">
            <div class="gg-notion-sync-source__head">
                <strong><?php echo esc_html($source['label']); ?></strong>
                <?php echo wp_kses($this->badge($source['available'], $source['enabled']), self::BADGE_HTML); ?>
            </div>
            <?php if ($source['available']) : ?>
                <div class="gg-notion-sync-source__meta"><?php echo esc_html($this->statLine($stat)); ?></div>
                <div class="gg-notion-sync-source__controls">
                    <label class="gg-notion-sync-source__toggle">
                        <input type="checkbox" class="gg-notion-sync-source__enabled" <?php checked($source['enabled']); ?> />
                        <?php echo esc_html__('Sync to Notion', 'gather-grove-notion-sync'); ?>
                    </label>
                    <label class="gg-notion-sync-source__route">
                        <?php echo esc_html__('Database', 'gather-grove-notion-sync'); ?>
                        <?php $this->renderRouteControl($route, $databases, $defaultName); ?>
                    </label>
                    <span class="gg-notion-sync-source__saved" aria-live="polite"></span>
                </div>
            <?php else : ?>
                <p class="description"><?php printf(
                    /* translators: %s: the name of the plugin providing this source, e.g. "WooCommerce". */
                    esc_html__('Not installed. Activate %s and it syncs automatically.', 'gather-grove-notion-sync'),
                    esc_html($source['label'])
                ); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Per-source database picker: a dropdown of the workspace's databases when
     * we could fetch them, otherwise a plain ID field. Empty value = default.
     *
     * @param list<array{id:string,title:string,url?:string}> $databases
     */
    private function renderRouteControl(string $route, array $databases, string $defaultName): void
    {
        if ($databases === []) {
            ?>
            <input type="text" class="gg-notion-sync-source__db" value="<?php echo esc_attr($route); ?>" placeholder="<?php echo esc_attr__('default (database ID)', 'gather-grove-notion-sync'); ?>" />
            <?php
            return;
        }
        $known = false;
        ?>
        <select class="gg-notion-sync-source__db">
            <option value=""><?php printf(
                /* translators: %s: name of the default Notion database. */
                esc_html__('Default — %s', 'gather-grove-notion-sync'),
                esc_html($defaultName)
            ); ?></option>
            <?php foreach ($databases as $db) :
                $dbId = (string) $db['id'];
                if ($dbId === $route) {
                    $known = true;
                }
                ?>
                <option value="<?php echo esc_attr($dbId); ?>" <?php selected($dbId, $route); ?>>
                    <?php echo esc_html((string) ($db['title'] ?? $dbId)); ?>
                </option>
            <?php endforeach; ?>
            <?php if ($route !== '' && !$known) : ?>
                <option value="<?php echo esc_attr($route); ?>" selected><?php printf(
                    /* translators: %s: a Notion database ID typed in by hand rather than picked from the list. */
                    esc_html__('%s (custom)', 'gather-grove-notion-sync'),
                    esc_html($route)
                ); ?></option>
            <?php endif; ?>
        </select>
        <?php
    }

    private function renderWebhookCard(): void
    {
        $url       = esc_url_raw(rest_url(WebhookEndpoint::REST_NAMESPACE . '/ingest'));
        $byConst   = WebhookEndpoint::secretConstant() !== null;
        $hasSecret = $byConst || (string) get_option(WebhookEndpoint::OPTION_SECRET, '') !== '';
        ?>
        <div class="gg-notion-sync-source" data-source="webhook">
            <div class="gg-notion-sync-source__head">
                <strong><?php echo esc_html__('Incoming Webhook', 'gather-grove-notion-sync'); ?></strong>
                <?php echo wp_kses($this->badge(true, $hasSecret), self::BADGE_HTML); ?>
            </div>
            <p class="description"><?php echo esc_html__('Let Zapier, Make, n8n, or any service POST JSON straight to Notion.', 'gather-grove-notion-sync'); ?></p>
            <div class="gg-notion-sync-source__controls">
                <label class="gg-notion-sync-source__route" style="flex:1 1 100%;">
                    <?php echo esc_html__('Endpoint URL', 'gather-grove-notion-sync'); ?>
                    <input type="text" readonly class="gg-notion-sync-source__url" value="<?php echo esc_attr($url); ?>"
                           onfocus="this.select()" style="width:100%;" />
                </label>
                <?php if ($byConst) : ?>
                    <p class="description"><?php echo wp_kses(
                        __('Secret is set via the <code>GATHER_GROVE_NOTION_SYNC_WEBHOOK_SECRET</code> constant in wp-config.php.', 'gather-grove-notion-sync'),
                        ['code' => []]
                    ); ?></p>
                <?php else : ?>
                    <label class="gg-notion-sync-source__route" style="flex:1 1 100%;">
                        <?php echo esc_html__('Secret', 'gather-grove-notion-sync'); ?> <small><?php echo wp_kses(
                            __('(send as the <code>X-GG-Webhook-Secret</code> header)', 'gather-grove-notion-sync'),
                            ['code' => []]
                        ); ?></small>
                        <input type="text" readonly class="gg-notion-sync-source__secret" value=""
                               placeholder="<?php echo esc_attr($hasSecret
                                   ? __('•••••••• (set — generate to replace)', 'gather-grove-notion-sync')
                                   : __('not set — generate to enable', 'gather-grove-notion-sync')); ?>"
                               onfocus="this.select()" style="width:100%;" />
                    </label>
                    <button type="button" class="button gg-notion-sync-webhook-gen"><?php echo esc_html__('Generate secret', 'gather-grove-notion-sync'); ?></button>
                    <?php if ($hasSecret) : ?>
                        <button type="button" class="button gg-notion-sync-webhook-clear"><?php echo esc_html__('Disable (clear secret)', 'gather-grove-notion-sync'); ?></button>
                    <?php endif; ?>
                    <span class="gg-notion-sync-source__saved" aria-live="polite"></span>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /* -------------------------------------------------------------- Helpers */

    /**
     * The status pill for one source.
     *
     * ⚠ The variants are chosen for what each state MEANS to the reader, not
     * for how much it stands out. "Not installed" is muted because it is a
     * neutral fact about a plugin you have not chosen to run — colouring it
     * blue made five greyed-out cards shout for attention. "Off" is a warning,
     * not an error: you turned it off on purpose, and nothing is broken.
     */
    /** badge() builds one <span>; wp_kses() with this list is the escaping at each echo. */
    private const BADGE_HTML = ['span' => ['class' => []]];

    private function badge(bool $available, bool $enabled): string
    {
        if (!$available) {
            return '<span class="gg-badge gg-badge--muted">'
                . esc_html__('Not installed', 'gather-grove-notion-sync') . '</span>';
        }
        if (!$enabled) {
            return '<span class="gg-badge gg-badge--warning">'
                . esc_html__('Off', 'gather-grove-notion-sync') . '</span>';
        }
        return '<span class="gg-badge gg-badge--success">'
            . esc_html__('Active', 'gather-grove-notion-sync') . '</span>';
    }

    /** @param array{count:int,last:?string} $stat */
    private function statLine(array $stat): string
    {
        if ($stat['count'] === 0) {
            return __('Nothing synced yet.', 'gather-grove-notion-sync');
        }

        $synced = sprintf(
            /* translators: %s: number of records synced to Notion from this source. */
            _n('%s synced', '%s synced', $stat['count'], 'gather-grove-notion-sync'),
            number_format_i18n($stat['count'])
        );

        if ($stat['last'] !== null) {
            $ts = strtotime($stat['last'] . ' UTC');
            if ($ts !== false) {
                return sprintf(
                    /* translators: 1: count synced, e.g. "12 synced". 2: human-readable time difference, e.g. "3 hours". */
                    __('%1$s · last %2$s ago', 'gather-grove-notion-sync'),
                    $synced,
                    human_time_diff($ts, time())
                );
            }
        }

        return $synced;
    }

}
