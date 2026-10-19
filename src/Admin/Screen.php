<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * What every Notion Sync admin screen is made of.
 *
 * ## 🔑 Why a base class and not a trait
 *
 * `Settings` was 2,332 lines with fourteen constructor collaborators, and each
 * tab needs a different three or four of them. Splitting the tabs out is what
 * makes that tractable — but each extracted screen then needs the same handful
 * of primitives, and copying them into four files is how they drift.
 *
 * `Integrations\SourcesScreen` already proved the shape: a tab that owns its own
 * render AND its own `wp_ajax_*` handlers, constructed in `Plugin::boot()`,
 * called by `Settings::renderPage()`. This is that shape, made reusable.
 *
 * Rendering itself goes through {@see Ui} — cards, badges, banners, empty
 * states, tables. What lives here is the smaller stuff a screen needs that is
 * not a visual component: escaping translated prose, the AJAX preamble, and
 * knowing its own tab URLs.
 *
 * @since 0.48.0
 */
abstract class Screen
{
    /**
     * Inline tags permitted inside a translated string.
     *
     * The screens' prose names Notion and Elementor UI elements mid-sentence
     * (`•••` → **Connections**), and §8 forbids splitting a sentence into
     * fragments to avoid markup.
     */
    protected const INLINE_HTML = [
        'code'   => [],
        'strong' => [],
        'em'     => [],
        'br'     => [],
    ];

    /** INLINE_HTML plus anchors, for the few strings that link somewhere. */
    protected const INLINE_HTML_LINK = [
        'code'   => [],
        'strong' => [],
        'em'     => [],
        'br'     => [],
        'a'      => ['href' => [], 'target' => [], 'rel' => []],
    ];

    public function __construct(protected readonly AdminContext $ctx)
    {
    }

    /** Echoes a translated string carrying inline markup. */
    protected function help(string $translated): void
    {
        echo wp_kses($translated, static::INLINE_HTML); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses() is the escaping.
    }

    /** As help(), for a string that also carries a link. */
    protected function helpLink(string $translated): void
    {
        echo wp_kses($translated, static::INLINE_HTML_LINK);
    }

    /**
     * As helpLink(), but RETURNS the escaped markup — for handing to a helper
     * that takes an already-escaped block, such as `Ui::banner()`'s body slot.
     */
    protected function helpLinkMarkup(string $translated): string
    {
        return wp_kses($translated, static::INLINE_HTML_LINK);
    }

    /**
     * The preamble every AJAX handler shares.
     *
     * 🔑 Capability first, then nonce. Both, always — a nonce proves the request
     * came from our form, a capability proves the person is allowed to make it,
     * and neither implies the other.
     */
    /**
     * The AJAX capability guard. Every `wp_ajax_*` handler calls this and then
     * `check_ajax_referer()` **in its own body** — the nonce check used to live
     * in here too, but a check inside a helper is invisible to the static
     * scanners the WordPress.org review runs (`docs/wporg-compliance-standard.md`
     * §4), so each handler now shows both halves of the guard in the function
     * that reads `$_POST`.
     */
    protected function requireAjaxAdmin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error('forbidden', 403);
        }
    }

    /** The admin-post/redirect guard, for the non-AJAX handlers. */
    protected function requireAdmin(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Forbidden', 'gather-grove-notion-sync'), 403);
        }
    }

    protected function tabUrl(string $slug): string
    {
        return add_query_arg(['page' => $this->ctx->pageSlug, 'tab' => $slug], $this->ctx->baseUrl());
    }

    /**
     * Human label for a logged action.
     *
     * The stored value is a slug and stays one — Logger queries and groups by it
     * — so the label is looked up at render time. An unknown slug falls back to
     * an underscore-swap rather than rendering blank, which keeps a future
     * action kind readable before anyone translates it.
     */
    protected function actionLabel(string $action): string
    {
        $labels = [
            'created'           => __('created', 'gather-grove-notion-sync'),
            'updated'           => __('updated', 'gather-grove-notion-sync'),
            'skipped'           => __('skipped', 'gather-grove-notion-sync'),
            'failed'            => __('failed', 'gather-grove-notion-sync'),
            'dedup_conflict'    => __('dedup conflict', 'gather-grove-notion-sync'),
            'aggregate_skipped' => __('aggregate skipped', 'gather-grove-notion-sync'),
            'body_skipped'      => __('body skipped', 'gather-grove-notion-sync'),
            'date_repaired'     => __('date repaired', 'gather-grove-notion-sync'),
            'mail_failed'       => __('mail failed', 'gather-grove-notion-sync'),
            'email_changed'     => __('email changed', 'gather-grove-notion-sync'),
            'email_conflict'    => __('email conflict', 'gather-grove-notion-sync'),
            'privacy_erased'    => __('personal data erased', 'gather-grove-notion-sync'),
        ];

        return $labels[$action] ?? str_replace('_', ' ', $action);
    }

    /** Renders the screen's tab body. */
    abstract public function render(): void;

    /** Hooks this screen's own handlers. */
    abstract public function register(): void;
}
