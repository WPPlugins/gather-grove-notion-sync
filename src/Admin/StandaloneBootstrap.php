<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Adds Notion Sync's own admin menu when the Gather Grove shell is absent
 * (admin-shell-contract.md §6). Notion Sync stays a child of WP Settings — the
 * historical location, preserved so standalone users see no change.
 */
final class StandaloneBootstrap
{
    public static function register(): void
    {
        add_action('admin_menu', array(self::class, 'addMenu'));
    }

    public static function addMenu(): void
    {
        add_options_page(
            'Gather Grove Sync for Notion',
            'Gather Grove Sync for Notion',
            'manage_options',
            'gather-grove-notion-sync',
            array(Module::class, 'render_menu')
        );
    }
}
