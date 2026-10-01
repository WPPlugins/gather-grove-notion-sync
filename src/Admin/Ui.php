<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Cards, badges, banners and empty states — core's component layer, as the
 * handful of helpers every Notion Sync screen renders through.
 *
 * ## 🔑 Why a helper and not a convention
 *
 * This plugin had cards. It had badges. It had banners. It had written all
 * three itself, in `notion-sync-admin.css`, with **hardcoded hex colours** —
 * `#e8efe5` for success, `#8f3a3a` for error, `#fbf0d9` for warning. So a
 * studio whose palette is Hearth or River got sage-green "created" pills beside
 * their own terracotta buttons, on the same screen, and no setting could change
 * it. Core ships `badges.css`, `banners.css`, `cards.css` and `empty-state.css`,
 * all driven by the same `--gg-color-*` tokens as everything else, and this
 * plugin vendored exactly one of the five (`admin-chrome.css`) and used none.
 *
 * The fix is not a stylesheet — the markup never named the classes. It is every
 * screen emitting the same markup for the same idea, which is what a helper
 * guarantees and a convention hopes for. `AdminComponentParityTest` asserts the
 * agreement in both directions: every component core ships is registered, and no
 * screen falls back to the markup these replace.
 *
 * ## Escaping
 *
 * Every string is escaped here, at the point of echo. Callers pass plain text.
 * The one exception is `$actions_html`, documented as already-escaped markup
 * because a button is markup.
 *
 * 🔑 The helpers ECHO rather than return. A helper that returns escaped markup
 * is safe and reads as unescaped at every `printf( '%s', Ui::badge() )` — which
 * is the shape wp.org's automated pass flags. Echoing means the escape and the
 * output are the same statement.
 *
 * @since 0.46.0
 */
final class Ui
{
    /**
     * Opens a card. Pair with {@see cardClose()}.
     *
     * @param string $title       Heading, or '' for a plain surface.
     * @param string $help        Muted line under the heading. May carry the
     *                            inline markup Settings::help() allows.
     * @param string $actionsHtml Already-escaped markup for the head's right side.
     * @param string $meta        Small dimmed note beside the title, e.g. "(optional)".
     */
    public static function cardOpen(string $title = '', string $help = '', string $actionsHtml = '', string $meta = ''): void
    {
        echo '<section class="gg-card gg-notion-sync-card">';

        if ($title !== '' || $actionsHtml !== '') {
            echo '<header class="gg-notion-sync-card__head">';

            if ($title !== '') {
                printf(
                    '<h2 class="gg-card__title">%s%s</h2>',
                    esc_html($title),
                    $meta !== ''
                        ? ' <span class="gg-card__subtitle">' . esc_html($meta) . '</span>'
                        : ''
                );
            }

            if ($actionsHtml !== '') {
                // Already escaped by the caller — a button is markup.
                echo '<div class="gg-notion-sync-card__actions">' . wp_kses($actionsHtml, self::BLOCK_HTML) . '</div>';
            }

            echo '</header>';
        }

        if ($help !== '') {
            // The caller passes a translated string that may carry <strong>,
            // <code>, <em>; wp_kses is the escaping, as in Settings::help().
            echo '<p class="gg-card__help">' . wp_kses($help, self::INLINE_HTML) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses() is the escaping.
        }
    }

    public static function cardClose(): void
    {
        echo '</section>';
    }

    /**
     * A status pill.
     *
     * @param string $variant success | warning | error | info | neutral | muted | accent | violet.
     */
    public static function badge(string $label, string $variant = 'neutral'): void
    {
        printf(
            '<span class="gg-badge gg-badge--%s">%s</span>',
            esc_attr($variant),
            esc_html($label)
        );
    }

    /**
     * The badge variant for one activity-log action.
     *
     * ⚠ A map, not a class built from the slug. The old markup interpolated the
     * action straight into a class name — `gg-notion-sync-badge--{$action}` —
     * so a new action kind silently rendered an unstyled pill, which is how
     * `aggregate_skipped` and `body_skipped` went uncoloured. An action with no
     * entry here gets `neutral`, which is a deliberate look rather than none.
     */
    public static function actionVariant(string $action): string
    {
        return [
            'created'           => 'success',
            'updated'           => 'info',
            'skipped'           => 'muted',
            'failed'            => 'error',
            'dedup_conflict'    => 'warning',
            'aggregate_skipped' => 'warning',
            'body_skipped'      => 'warning',
            'date_repaired'     => 'info',
            'mail_failed'       => 'warning',
        ][$action] ?? 'neutral';
    }

    /**
     * An inline banner — for state that belongs to a section, not the page.
     *
     * A warning or error is `role="alert"`, the rest `role="status"`, so a
     * screen reader announces a change of state the way core's component docs
     * ask. WordPress's own `notice notice-*` says nothing to a screen reader at
     * all, which is half of why this replaces it.
     *
     * @param string $variant success | warning | error | info.
     * @param string $bodyHtml Extra already-escaped markup inside the banner.
     */
    public static function banner(string $message, string $variant = 'info', string $title = '', string $bodyHtml = ''): void
    {
        printf(
            '<div class="gg-banner gg-banner--%1$s" role="%2$s"><div class="gg-banner__body">%3$s%4$s%5$s</div></div>',
            esc_attr($variant),
            in_array($variant, ['warning', 'error'], true) ? 'alert' : 'status',
            $title !== '' ? '<strong class="gg-banner__title">' . esc_html($title) . '</strong>' : '',
            wp_kses($message, self::INLINE_HTML),
            wp_kses($bodyHtml, self::BLOCK_HTML)
        );
    }

    /**
     * The nothing-here-yet state, with the way out of it.
     *
     * 🚨 There were none of these. Every empty case on every tab was
     * `<p><em>…</em></p>` — the same weight as a footnote, for the moment a
     * screen has the most to explain and the least to show.
     *
     * @param string $actionsHtml Already-escaped markup, usually one button.
     */
    public static function emptyState(string $title, string $description = '', string $actionsHtml = '', bool $compact = false): void
    {
        printf('<div class="gg-empty-state%s">', $compact ? ' gg-empty-state--compact' : '');
        printf('<h3 class="gg-empty-state__title">%s</h3>', esc_html($title));

        if ($description !== '') {
            echo '<p class="gg-empty-state__description">' . wp_kses($description, self::INLINE_HTML) . '</p>';
        }

        if ($actionsHtml !== '') {
            echo '<div class="gg-empty-state__actions">' . wp_kses($actionsHtml, self::BLOCK_HTML) . '</div>';
        }

        echo '</div>';
    }

    /**
     * Opens a table. Pair with {@see tableClose()}.
     *
     * ⚠ Not `widefat striped`. That markup is what makes a screen read as stock
     * WordPress settings rather than as this product; these rows are
     * purpose-built and sit inside a card. The scroll wrapper is not optional —
     * the diagnostics preview has four columns of arbitrary user data and would
     * otherwise scroll the whole page sideways on a narrow window.
     *
     * @param array<int, string> $headings Column headings; '' for an unlabelled column.
     * @param array<int, string> $widths   Optional inline widths, by index.
     */
    public static function tableOpen(array $headings, array $widths = []): void
    {
        echo '<div class="gg-notion-sync-table__scroll"><table class="gg-notion-sync-table"><thead><tr>';

        foreach ($headings as $i => $heading) {
            if (isset($widths[$i]) && $widths[$i] !== '') {
                printf('<th scope="col" style="width:%s">%s</th>', esc_attr($widths[$i]), esc_html($heading));
            } else {
                printf('<th scope="col">%s</th>', esc_html($heading));
            }
        }

        echo '</tr></thead><tbody>';
    }

    public static function tableClose(): void
    {
        echo '</tbody></table></div>';
    }

    /** One row that says the table is empty. */
    public static function emptyRow(string $message, int $columns): void
    {
        printf('<tr><td colspan="%d" class="gg-notion-sync-table__empty">%s</td></tr>', absint($columns), esc_html($message));
    }

    /** Muted secondary text — a form id under a name, a note under a value. */
    public static function muted(string $text): void
    {
        printf('<span class="gg-notion-sync-muted">%s</span>', esc_html($text));
    }

    /**
     * Inline tags permitted inside a translated string passed to these helpers.
     *
     * The same allowlist Settings::help() uses: this screen's prose names Notion
     * and Elementor UI elements mid-sentence, and §8 forbids splitting a
     * sentence into fragments to avoid markup.
     */
    private const INLINE_HTML = [
        'strong' => [],
        'em'     => [],
        'code'   => [],
    ];

    /**
     * The slots that take an already-built block — a card's action row, a
     * banner's body list. Callers escape what they build; wp_kses() at the
     * echo is what the wp.org reviewers' scanner reads, and this list is the
     * contract for what those blocks may contain.
     */
    private const BLOCK_HTML = [
        'p'      => ['class' => []],
        'div'    => ['class' => []],
        'span'   => ['class' => []],
        'ul'     => ['class' => []],
        'li'     => ['class' => []],
        'strong' => [],
        'em'     => [],
        'code'   => [],
        'br'     => [],
        'a'      => ['href' => [], 'target' => [], 'rel' => [], 'class' => []],
        'button' => ['type' => [], 'class' => [], 'disabled' => [], 'data-*' => true],
    ];
}
