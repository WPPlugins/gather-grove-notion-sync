<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Detects HTML-encoded form field values (third-party repeater fields such as
 * the Yeekit Elementor repeater submit their rows as a single `<ol>/<ul>` blob
 * instead of structured fields) and renders them into either readable plain
 * text — for storage in a Notion `rich_text` property — or a list of nested
 * bulleted-list Notion blocks for the page-body submission log.
 */
final class HtmlValueRenderer
{
    private const BLOCK_TEXT_LIMIT = 2000;

    public static function looksLikeHtml(string $value): bool
    {
        if ($value === '') {
            return false;
        }
        return preg_match('/<\s*(ol|ul|li|p|div|br|table|tr|td)\b/i', $value) === 1;
    }

    /**
     * Single-line readable summary suitable for a Notion `rich_text` property.
     * Repeater rows joined with " — ", inner fields joined with " | ".
     */
    public static function toPlainText(string $html): string
    {
        $rows = self::parseRepeaterRows($html);
        if ($rows !== []) {
            $parts = [];
            foreach ($rows as $i => $row) {
                $parts[] = '#' . ($i + 1) . ' ' . implode(' | ', $row);
            }
            return implode(' — ', $parts);
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- wp_strip_all_tags() is preferred and used whenever WordPress is loaded; the branch behind function_exists() exists so this renderer stays unit-testable outside WordPress.
        $text = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($html) : strip_tags($html);
        $text = preg_replace('/\s+/u', ' ', (string) $text) ?? '';
        return trim($text);
    }

    /**
     * Notion blocks for the page-body activity log. For a parsed repeater,
     * returns one bulleted-list-item per row, each carrying its inner fields
     * as children (one nesting level — Notion's append API allows that in a
     * single call).
     *
     * @return list<array<string,mixed>>
     */
    public static function toNotionBlocks(string $html): array
    {
        $rows = self::parseRepeaterRows($html);
        if ($rows === []) {
            $text = self::toPlainText($html);
            return $text === '' ? [] : [self::bulletBlock($text, [])];
        }

        $blocks = [];
        foreach ($rows as $i => $row) {
            $children = [];
            foreach ($row as $cell) {
                $children[] = self::bulletBlock($cell, []);
            }
            $blocks[] = self::bulletBlock('Row ' . ($i + 1), $children);
        }
        return $blocks;
    }

    /**
     * Parse the outer `<ol>` of repeater rows into a list-of-lists. Each row
     * is a list of "Label : Value" strings (one per inner `<li>`). Empty rows
     * are skipped. Returns `[]` for non-repeater HTML; callers fall back to
     * generic stripping.
     *
     * @return list<list<string>>
     */
    private static function parseRepeaterRows(string $html): array
    {
        if (!self::looksLikeHtml($html)) {
            return [];
        }
        if (!class_exists(\DOMDocument::class)) {
            return self::parseRepeaterRowsRegex($html);
        }

        $doc  = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok   = $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return self::parseRepeaterRowsRegex($html);
        }

        $outer = null;
        foreach ($doc->getElementsByTagName('ol') as $candidate) {
            $outer = $candidate;
            break;
        }
        if (!$outer instanceof \DOMElement) {
            return [];
        }

        $rows = [];
        foreach ($outer->childNodes as $rowNode) {
            if (!$rowNode instanceof \DOMElement || strtolower($rowNode->tagName) !== 'li') {
                continue;
            }
            $cells = [];
            foreach ($rowNode->getElementsByTagName('li') as $inner) {
                $text = preg_replace('/\s+/u', ' ', (string) $inner->textContent) ?? '';
                $text = trim($text);
                if ($text !== '') {
                    $cells[] = $text;
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    private static function parseRepeaterRowsRegex(string $html): array
    {
        if (!preg_match('/<ol[^>]*>(.*?)<\/ol>/is', $html, $outer)) {
            return [];
        }
        if (!preg_match_all('/<li\b[^>]*>(.*?)<\/li>/is', $outer[1], $rowMatches)) {
            return [];
        }
        $rows = [];
        foreach ($rowMatches[1] as $rowContent) {
            if (!preg_match_all('/<li\b[^>]*>(.*?)<\/li>/is', $rowContent, $innerMatches)) {
                continue;
            }
            $cells = [];
            foreach ($innerMatches[1] as $cell) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- see the note on the same fallback above.
                $stripped = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($cell) : strip_tags($cell);
                $cleaned  = preg_replace('/\s+/u', ' ', (string) $stripped) ?? '';
                $cleaned  = trim($cleaned);
                if ($cleaned !== '') {
                    $cells[] = $cleaned;
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        return $rows;
    }

    /**
     * @param list<array<string,mixed>> $children
     * @return array<string,mixed>
     */
    private static function bulletBlock(string $text, array $children): array
    {
        $block = [
            'object'             => 'block',
            'type'               => 'bulleted_list_item',
            'bulleted_list_item' => [
                'rich_text' => [['type' => 'text', 'text' => ['content' => mb_substr($text, 0, self::BLOCK_TEXT_LIMIT)]]],
            ],
        ];
        if ($children !== []) {
            $block['bulleted_list_item']['children'] = $children;
        }
        return $block;
    }
}
