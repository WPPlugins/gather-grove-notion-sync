<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Settings;

/**
 * The Notion Sync shell module — the render callbacks the Admin Shell (or the
 * standalone bootstrap) invokes. See admin-shell-contract.md §3–§4.
 *
 * Notion Sync has no service container or singleton, and its `Settings` page is
 * a live object wired with ~14 dependencies in Plugin::boot(). Rather than
 * re-instantiate it, boot() hands the already-built instance to {@see bind()}
 * and these static callbacks delegate to it — the cheapest bridge with the
 * least new surface.
 */
final class Module
{
    private static ?Settings $settings = null;

    /** Called once from Plugin::boot() with the live, fully-wired Settings object. */
    public static function bind(Settings $settings): void
    {
        self::$settings = $settings;
    }

    /**
     * Shell `menu_callback` (contract §4.1) — renders the whole tabbed page. The
     * module owns the screen entirely; the shell does not wrap it.
     */
    public static function render_menu(): void
    {
        self::$settings?->renderPage();
    }

    /**
     * Shell `settings_tab` (contract §4.2) — a pointer to the full page, mirroring
     * Migrate. We deliberately do not cram Notion Sync's five tabs into one GG
     * Settings tab; the real configuration lives on the module's own page.
     */
    public static function render_settings_tab(): void
    {
        // Hard-coded modular slug (matches AdminContext::modular()); this callback
        // only ever runs when the shell is present, so the page exists.
        $url = admin_url('admin.php?page=gg-notion-sync');
        ?>
        <h2><?php esc_html_e('Notion Sync', 'gather-grove-notion-sync'); ?></h2>
        <p>
            <?php
            printf(
                /* translators: %s: link to the Notion Sync admin page. */
                esc_html__('Notion Sync settings live on their own page. %s', 'gather-grove-notion-sync'),
                '<a href="' . esc_url($url) . '">' . esc_html__('Open Notion Sync →', 'gather-grove-notion-sync') . '</a>'
            );
            ?>
        </p>
        <?php
    }
}
