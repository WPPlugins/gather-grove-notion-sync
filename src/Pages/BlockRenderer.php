<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Pages;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Notion blocks → HTML a Space page can render.
 *
 * ## 🚨 This output is shown to members, so it is escaped here and not later
 *
 * A wiki page is authored in Notion by the studio, but "authored by someone you
 * trust" is not the same as "safe to echo": Notion rich text carries arbitrary
 * link hrefs, and a page can be shared with anyone the workspace lets edit it.
 * Every string that leaves this class has been through `esc_html()`, and every
 * URL through `esc_url()` with a scheme allowlist. Communities can echo the
 * result directly, which is the only contract that survives a sibling plugin
 * forgetting to escape.
 *
 * ## What is rendered, and what is deliberately not
 *
 * The blocks a studio actually writes a class schedule or a retreat FAQ with:
 * paragraphs, three heading levels, both list kinds, to-dos, quotes, callouts,
 * code, dividers, images, bookmarks and toggles. Nested children are rendered
 * one level deep — the depth a list-inside-a-list needs, without walking a tree
 * of unbounded size on a cron pass.
 *
 * ⚠ Unsupported block types render NOTHING rather than a placeholder. A wiki
 * page with a synced database view in it should show the parts it can and stay
 * quiet about the rest; "[unsupported block]" scattered through a page reads as
 * broken software to a member who cannot act on it.
 *
 * @since 0.49.0
 */
final class BlockRenderer
{
    /** Schemes a link in Notion rich text may use. */
    private const SAFE_SCHEMES = ['http', 'https', 'mailto'];

    /**
     * @param list<array<string,mixed>> $blocks
     */
    public static function toHtml(array $blocks): string
    {
        $html = '';
        $list = null; // 'ul' | 'ol' — open list being accumulated.

        foreach ($blocks as $block) {
            $type = (string) ($block['type'] ?? '');
            $tag  = match ($type) {
                'bulleted_list_item' => 'ul',
                'numbered_list_item' => 'ol',
                default              => null,
            };

            // Consecutive list items become ONE list. Emitting <ul> per item is
            // valid HTML and looks correct until a stylesheet puts space between
            // lists, at which point every bullet is its own paragraph.
            if ($tag !== $list) {
                if ($list !== null) {
                    $html .= '</' . $list . '>';
                }
                if ($tag !== null) {
                    $html .= '<' . $tag . ' class="gg-notion-page__list">';
                }
                $list = $tag;
            }

            $html .= self::block($block);
        }

        if ($list !== null) {
            $html .= '</' . $list . '>';
        }

        return $html;
    }

    /** @param array<string,mixed> $block */
    private static function block(array $block): string
    {
        $type = (string) ($block['type'] ?? '');
        $data = is_array($block[$type] ?? null) ? $block[$type] : [];
        $text = self::richText($data['rich_text'] ?? []);

        return match ($type) {
            'paragraph'          => $text === '' ? '' : '<p>' . $text . '</p>',
            'heading_1'          => '<h2>' . $text . '</h2>',
            'heading_2'          => '<h3>' . $text . '</h3>',
            'heading_3'          => '<h4>' . $text . '</h4>',
            'bulleted_list_item',
            'numbered_list_item' => '<li>' . $text . self::children($block) . '</li>',
            'to_do'              => self::todo($data, $text),
            'quote'              => '<blockquote>' . $text . '</blockquote>',
            'callout'            => '<aside class="gg-notion-page__callout">' . $text . '</aside>',
            'code'               => '<pre class="gg-notion-page__code"><code>' . esc_html(self::plainText($data['rich_text'] ?? [])) . '</code></pre>',
            'divider'            => '<hr />',
            'image'              => self::image($data),
            'bookmark'           => self::bookmark($data),
            'toggle'             => '<details class="gg-notion-page__toggle"><summary>' . $text . '</summary>' . self::children($block) . '</details>',

            // ⚠ Silence, not a placeholder. See the class docblock.
            default              => '',
        };
    }

    /** @param array<string,mixed> $data */
    private static function todo(array $data, string $text): string
    {
        return sprintf(
            '<div class="gg-notion-page__todo"><input type="checkbox" disabled%s /> <span>%s</span></div>',
            ($data['checked'] ?? false) === true ? ' checked' : '',
            $text
        );
    }

    /** @param array<string,mixed> $data */
    private static function image(array $data): string
    {
        $url = self::url($data['external']['url'] ?? ($data['file']['url'] ?? ''));

        if ($url === '') {
            return '';
        }

        $caption = self::plainText($data['caption'] ?? []);

        return sprintf(
            '<figure class="gg-notion-page__image"><img src="%s" alt="%s" loading="lazy" />%s</figure>',
            $url,
            esc_attr($caption),
            $caption !== '' ? '<figcaption>' . esc_html($caption) . '</figcaption>' : ''
        );
    }

    /** @param array<string,mixed> $data */
    private static function bookmark(array $data): string
    {
        $url = self::url($data['url'] ?? '');

        if ($url === '') {
            return '';
        }

        $caption = self::plainText($data['caption'] ?? []);

        return sprintf(
            '<p class="gg-notion-page__bookmark"><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
            $url,
            esc_html($caption !== '' ? $caption : $url)
        );
    }

    /**
     * One level of nested children, when the fetcher attached them.
     *
     * @param array<string,mixed> $block
     */
    private static function children(array $block): string
    {
        $children = $block['__children'] ?? null;

        return is_array($children) && $children !== [] ? self::toHtml($children) : '';
    }

    /**
     * Notion rich text → escaped inline HTML.
     *
     * @param mixed $richText
     */
    private static function richText(mixed $richText): string
    {
        if (!is_array($richText)) {
            return '';
        }

        $out = '';

        foreach ($richText as $span) {
            if (!is_array($span)) {
                continue;
            }

            $content = esc_html((string) ($span['plain_text'] ?? ''));

            if ($content === '') {
                continue;
            }

            $annotations = is_array($span['annotations'] ?? null) ? $span['annotations'] : [];

            if (($annotations['code'] ?? false) === true) {
                $content = '<code>' . $content . '</code>';
            }
            if (($annotations['bold'] ?? false) === true) {
                $content = '<strong>' . $content . '</strong>';
            }
            if (($annotations['italic'] ?? false) === true) {
                $content = '<em>' . $content . '</em>';
            }
            if (($annotations['strikethrough'] ?? false) === true) {
                $content = '<s>' . $content . '</s>';
            }
            if (($annotations['underline'] ?? false) === true) {
                $content = '<u>' . $content . '</u>';
            }

            $href = self::url($span['href'] ?? '');

            if ($href !== '') {
                $content = sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', $href, $content);
            }

            $out .= $content;
        }

        return $out;
    }

    /** @param mixed $richText */
    public static function plainText(mixed $richText): string
    {
        if (!is_array($richText)) {
            return '';
        }

        $out = '';
        foreach ($richText as $span) {
            if (is_array($span)) {
                $out .= (string) ($span['plain_text'] ?? '');
            }
        }

        return $out;
    }

    /**
     * An escaped URL, or '' if it is not one we will emit.
     *
     * 🚨 The scheme allowlist is the point. `esc_url()` alone permits schemes
     * this has no business rendering into a members-facing page, and a link
     * href is the one place in a Notion page where arbitrary text becomes a
     * live target.
     */
    private static function url(mixed $raw): string
    {
        $raw = is_string($raw) ? trim($raw) : '';

        if ($raw === '') {
            return '';
        }

        $scheme = strtolower((string) wp_parse_url($raw, PHP_URL_SCHEME));

        if (!in_array($scheme, self::SAFE_SCHEMES, true)) {
            return '';
        }

        return esc_url($raw);
    }
}
