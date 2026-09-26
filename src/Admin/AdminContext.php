<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Where the Notion Sync admin page currently lives.
 *
 * The same `Settings` page renders in two places depending on whether the
 * Gather Grove Admin Shell is present (ADR 0001 / admin-shell-contract.md):
 *
 *   - **standalone** — the historical home under WP Settings:
 *     `options-general.php?page=gather-grove-notion-sync`.
 *   - **modular** — folded under the unified Gather Grove menu as a submenu:
 *     `admin.php?page=gg-notion-sync` (the shell builds the slug as `gg-<id>`,
 *     see GatherGrove\Core\Admin\Shell\Menu::menu_slug_for).
 *
 * Page slug, parent file, and the admin_enqueue hook/screen-id all differ
 * between the two. This immutable value object carries those three facts so the
 * Settings page can build its tab links, redirects, and asset gates correctly in
 * either mode instead of hard-coding the standalone slug + `options-general.php`.
 */
final class AdminContext
{
    private function __construct(
        public readonly string $pageSlug,
        public readonly string $parentFile,
        public readonly string $screenMatch
    ) {
    }

    /** Historical home: a child of WP Settings. */
    public static function standalone(): self
    {
        return new self(
            'gather-grove-notion-sync',
            'options-general.php',
            'settings_page_gather-grove-notion-sync'
        );
    }

    /**
     * Folded under the Gather Grove shell. Mirrors
     * GatherGrove\Core\Admin\Shell\Menu::menu_slug_for('notion-sync') = 'gg-notion-sync'.
     * The full screen id is `gather-grove_page_gg-notion-sync`; we match on the
     * stable `gg-notion-sync` fragment.
     */
    public static function modular(): self
    {
        return new self(
            'gg-notion-sync',
            'admin.php',
            'gg-notion-sync'
        );
    }

    /** Base admin URL for redirects / tab links (replaces admin_url('options-general.php')). */
    public function baseUrl(): string
    {
        return admin_url($this->parentFile);
    }

    /**
     * Whether the given screen id is our admin page. A substring test satisfies
     * both modes: the standalone id contains its full `settings_page_…` match,
     * and the modular id (`gather-grove_page_gg-notion-sync`) contains `gg-notion-sync`.
     */
    public function ownsScreen(string $screenId): bool
    {
        return '' !== $screenId && str_contains($screenId, $this->screenMatch);
    }

    /** Same test against the admin_enqueue_scripts hook suffix. */
    public function ownsHook(string $hook): bool
    {
        return $this->ownsScreen($hook);
    }
}
