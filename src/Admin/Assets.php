<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The stylesheets this plugin's admin is built from.
 *
 * ## 🚨 Why these are handles resolved through core, not files in this repo
 *
 * Notion Sync carried hand-copied mirrors: `assets/css/tokens/tokens.css` and
 * `assets/css/components/admin-chrome.css`, copied out of core at some point and
 * never copied again. By 0.41.3 both had drifted from the vendored core sitting
 * beside them — which is the exact failure `bin/vendor-core.sh` warns about in
 * its own header, naming this plugin. A copy nobody re-copies is a fork.
 *
 * A HANDLE pointing at `Core::asset_url()` resolves to whichever vendored copy
 * won version arbitration, so re-vendoring updates the CSS with everything else
 * and there is nothing left to forget. It also means the browser fetches the
 * sheets in parallel rather than sequentially through `@import`, and a sheet
 * that fails to load is a 404 in the network panel rather than a silently
 * absent rule.
 *
 * {@see \GatherGrove\NotionSync\Tests\Unit\AdminComponentParityTest} asserts
 * COMPONENTS against the directory core actually ships, so a component core adds
 * arrives as a failing test rather than as a screen that quietly does not use it.
 *
 * @since 0.46.0
 */
final class Assets
{
    public const TOKENS = 'gg-tokens';

    /**
     * Core's component layer — one registered handle each.
     *
     * @var array<string, string>
     */
    public const COMPONENTS = [
        'gg-component-admin-chrome' => 'admin-chrome.css',
        'gg-component-badges'       => 'badges.css',
        'gg-component-banners'      => 'banners.css',
        'gg-component-cards'        => 'cards.css',
        'gg-component-empty-state'  => 'empty-state.css',
        'gg-component-swatches'     => 'swatches.css',
    ];

    /** Whether the vendored core is loadable — it owns the token and component URLs. */
    private static function coreAvailable(): bool
    {
        return class_exists('\\GatherGrove\\Core\\Core');
    }

    /**
     * Register tokens + components, then return the handles to depend on.
     *
     * ⚠ Registering rather than enqueueing the components directly, then naming
     * them as dependencies of this plugin's own sheet, is what guarantees they
     * load BEFORE it. A plugin rule that lands before the component it overrides
     * is the sort of bug that only shows on someone else's cache.
     *
     * @return list<string>
     */
    public static function register(): array
    {
        if (!self::coreAvailable()) {
            return [];
        }

        $version = \GatherGrove\Core\Core::VERSION;

        if (!wp_style_is(self::TOKENS, 'registered')) {
            wp_register_style(
                self::TOKENS,
                \GatherGrove\Core\Core::asset_url('tokens/tokens.css'),
                [],
                $version
            );
        }

        $handles = [];

        foreach (self::COMPONENTS as $handle => $file) {
            if (!wp_style_is($handle, 'registered')) {
                // 🔑 The Admin Shell may already serve admin-chrome.css under
                // its own handle on this screen. An alias (no src, one
                // dependency) keeps the component list complete without the
                // browser fetching the same file twice.
                if ($file === 'admin-chrome.css' && wp_style_is('gg-admin-chrome', 'registered')) {
                    wp_register_style($handle, false, ['gg-admin-chrome'], $version);
                } else {
                    wp_register_style(
                        $handle,
                        \GatherGrove\Core\Core::asset_url('assets/css/components/' . $file),
                        [self::TOKENS],
                        $version
                    );
                }
            }

            wp_enqueue_style($handle);
            $handles[] = $handle;
        }

        return array_merge([self::TOKENS], $handles);
    }
}
