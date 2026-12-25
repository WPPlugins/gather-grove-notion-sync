<?php
/**
 * Plugin Name:       Gather Grove Sync for Notion
 * Description:       Sync WordPress data to Notion — Elementor, Contact Form 7, WPForms, Fluent Forms, WooCommerce orders, incoming webhooks, and any source via the public API. Auto-extends columns, merges duplicates, routes per form, backfills history.
 * Version:           0.56.3
 * Author:            Rob Hewitt / Gather Grove
 * Author URI:        https://gathergrove.io
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP:      8.2
 * Requires at least: 6.9
 * Text Domain:       gather-grove-notion-sync
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

// One copy of this plugin at a time. Must stay above everything else in this
// file, and use __DIR__, never our own constants: those may belong to the
// other copy (ecosystem-conventions §3).
require_once __DIR__ . '/vendor/gather-grove-core/gg-one-copy.php';
if (!GG_One_Copy::claim(__FILE__, defined('GATHER_GROVE_NOTION_SYNC_PLUGIN_FILE'), false)) {
    return;
}

define('GATHER_GROVE_NOTION_SYNC_VERSION', '0.56.3');
define('GATHER_GROVE_NOTION_SYNC_PLUGIN_FILE', __FILE__);
define('GATHER_GROVE_NOTION_SYNC_PLUGIN_DIR', plugin_dir_path(__FILE__));

require_once GATHER_GROVE_NOTION_SYNC_PLUGIN_DIR . 'src/Autoloader.php';

\GatherGrove\NotionSync\Autoloader::register();

/**
 * Gather Grove core — offer this plugin's vendored copy to the shared loader.
 *
 * Every Gather Grove plugin ships its own file-copy of core (vendored, like
 * tokens.css). GG_Core_Loader arbitrates at plugins_loaded:0 so the highest
 * Core::VERSION offered across all active GG plugins boots — see ADR 0001. The
 * unified Admin Shell host comes up from that winning copy; Notion Sync
 * registers as a submenu module at plugins_loaded:20 when the shell is present.
 * Must run at file-load time, before plugins_loaded fires.
 *
 * The offered version is a LITERAL, never \GatherGrove\Core\Core::VERSION: core
 * is deliberately NOT autoloaded here, so the class isn't loadable, and a
 * constant would read whichever copy loaded first, collapsing arbitration. Must
 * equal vendor/gather-grove-core/src/Core.php::VERSION; CoreOfferVersionTest
 * guards the bump and bin/vendor-core.sh prints the version it syncs.
 */
require_once GATHER_GROVE_NOTION_SYNC_PLUGIN_DIR . 'vendor/gather-grove-core/gg-core-loader.php';
GG_Core_Loader::offer(
    '0.99.0',
    GATHER_GROVE_NOTION_SYNC_PLUGIN_DIR . 'vendor/gather-grove-core/bootstrap.php'
);

// Activation-window guard: on a first-ever activation (no other GG plugin
// already active), this file loads after plugins_loaded has fired, so the
// loader's plugins_loaded:0 boot hook never runs — leaving core classes
// unloaded when Plugin::activate() runs. Boot the winning copy now. boot() is
// idempotent: a no-op on normal requests where the hook already ran.
if (did_action('plugins_loaded')) {
    GG_Core_Loader::boot();
}

register_activation_hook(__FILE__, [\GatherGrove\NotionSync\Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [\GatherGrove\NotionSync\Plugin::class, 'deactivate']);

add_action('plugins_loaded', static function (): void {
    (new \GatherGrove\NotionSync\Plugin())->boot();
});

/**
 * Public helper: push a submission into Notion from any source.
 *
 * Thin wrapper over \GatherGrove\NotionSync\Api::record() that returns the
 * sync result ('created'|'updated'|'failed'|'skipped'|'disabled'). Prefer this
 * over the 'gather_grove/notion_sync/submission' action when you want the
 * result back. See docs/PUBLIC_API.md for the payload contract.
 *
 * @param array<string,mixed> $payload
 */
if (!function_exists('gather_grove_notion_record')) {
    function gather_grove_notion_record(array $payload): string
    {
        return \GatherGrove\NotionSync\Api::record($payload);
    }
}

/**
 * Public helper: create or update ONE row, matched on a named column.
 *
 * For projecting current state — a member's lifecycle stage, a pipeline
 * position — rather than recording an event that happened. Unlike
 * gather_grove_notion_record(), it always merges on the column you name, and
 * writes no transcript into the page body. See docs/PUBLIC_API.md.
 *
 * Also available as the 'gather_grove/notion_sync/upsert_row' action for
 * fire-and-forget callers. Contract settled in bundle-handshakes.md §2.N+4.
 *
 * @param array<string,mixed> $payload
 */
if (!function_exists('gather_grove_notion_upsert_row')) {
    function gather_grove_notion_upsert_row(array $payload): string
    {
        return \GatherGrove\NotionSync\Api::upsert_row($payload);
    }
}
