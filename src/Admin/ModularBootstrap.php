<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Registers Notion Sync into the unified Gather Grove admin when the shell is
 * present (admin-shell-contract.md §2, §10.3). Fires on plugins_loaded:20.
 */
final class ModularBootstrap
{
    public static function register(): void
    {
        // `gather_grove/register_module` is the canonical cross-plugin shell hook
        // (contract §2); slash-style per ecosystem-conventions §1 and shared, so
        // it is not prefixed with this plugin's namespace.
        // phpcs:disable WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        do_action(
            'gather_grove/register_module',
            array(
                'id'             => 'notion-sync',
                // ⚠ Lazy on purpose: this fires on `plugins_loaded` priority 20 —
                // BEFORE `init` — and since WP 6.7 a `__()` that early emits a
                // `_load_textdomain_just_in_time` notice. The shell resolves these
                // through Contract::resolve() at render time (core 0.42.0+).
                'label'          => static fn(): string => __('Notion Sync', 'gather-grove-notion-sync'),
                'version'        => GATHER_GROVE_NOTION_SYNC_VERSION,
                'capability'     => 'manage_options',
                'placement'      => 'submenu',
                'icon'           => 'dashicons-cloud',
                'order'          => 60,
                'menu_callback'  => array(Module::class, 'render_menu'),
                'settings_tab'   => array(Module::class, 'render_settings_tab'),
                'rest_namespace' => null,
                'description'    => static fn(): string => __('Sync form entries and content to Notion.', 'gather-grove-notion-sync'),
            )
        );
        // phpcs:enable WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

        // After the shell's menu build (admin_menu@9).
        add_action('admin_menu', array(self::class, 'addFallbackMenu'), 10);
    }

    /**
     * 🚨 The shell draws its "Gather Grove" parent only at 2+ registered modules
     * (contract §13 R1), and every plugin now vendors core, so "the shell is
     * present" is always true. Alone on a site, Notion Sync was registering into
     * a menu that never appeared and had no admin page at all. When no parent
     * was built, register the same page slug under Settings — the historical
     * location — so the modular context's admin.php?page= URLs keep resolving.
     */
    public static function addFallbackMenu(): void
    {
        global $admin_page_hooks;
        if (!empty($admin_page_hooks['gather-grove'])) {
            return;
        }
        add_options_page(
            __('Gather Grove Sync for Notion', 'gather-grove-notion-sync'),
            __('Gather Grove Sync for Notion', 'gather-grove-notion-sync'),
            'manage_options',
            AdminContext::modular()->pageSlug,
            array(Module::class, 'render_menu')
        );
    }
}
