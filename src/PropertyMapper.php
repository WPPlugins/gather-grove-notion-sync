<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

final class PropertyMapper
{
    private const TEXT_LIMIT   = 2000;
    private const SELECT_LIMIT = 100;

    /**
     * Notion's own caps for the typed string properties.
     *
     * Over the cap is a 400, and a 400 is classed permanent, so it is never
     * retried — one over-long value would silently cost the whole submission,
     * every time, from any caller that does not validate its input (the REST
     * webhook and `gather_grove_notion_record()` do not).
     */
    private const EMAIL_LIMIT = 200;
    private const PHONE_LIMIT = 200;
    private const URL_LIMIT   = 2000;

    /**
     * @param array<string,mixed> $field
     * @param list<string>        $sharedFields
     * @param array{column_name?:string, column_type?:string, scope?:string}|null $override
     * @return array{name:string, definition:array<string,mixed>, value:array<string,mixed>|null}|null
     */
    public static function map(array $field, string $formName, array $sharedFields, ?array $override = null): ?array
    {
        $type     = (string) ($field['type'] ?? 'text');
        $label    = trim((string) ($field['title'] ?? $field['id'] ?? ''));
        $raw      = $field['value'] ?? '';
        $multiple = !empty($field['multiple']);

        if ($label === '') {
            return null;
        }
        if (in_array($type, Plugin::EXCLUDED_FIELD_TYPES, true)) {
            return null;
        }

        // Scope=skip: caller asked us not to sync this field at all.
        $scope = $override['scope'] ?? null;
        if ($scope === Plugin::FIELD_SCOPE_SKIP) {
            return null;
        }

        if (is_string($raw) && HtmlValueRenderer::looksLikeHtml($raw)) {
            $raw = HtmlValueRenderer::toPlainText($raw);
        }

        $name = self::resolveName($label, $formName, $sharedFields, $scope);

        $customName = isset($override['column_name']) ? trim((string) $override['column_name']) : '';
        if ($customName !== '') {
            $name = $customName;
        }

        $targetType = $override['column_type'] ?? null;
        if (is_string($targetType) && array_key_exists($targetType, Plugin::OVERRIDABLE_NOTION_TYPES)) {
            [$definition, $value] = self::buildDefinitionAndValueForNotionType($targetType, $raw, $multiple);
        } else {
            [$definition, $value] = self::buildDefinitionAndValue($type, $raw, $multiple);
        }

        return ['name' => $name, 'definition' => $definition, 'value' => $value];
    }

    /**
     * @param list<string> $sharedFields
     * @param string|null  $forcedScope Plugin::FIELD_SCOPE_SHARED forces bare label;
     *                                  Plugin::FIELD_SCOPE_FORM forces form-prefix;
     *                                  null = default (shared list wins).
     */
    private static function resolveName(string $label, string $formName, array $sharedFields, ?string $forcedScope = null): string
    {
        if ($forcedScope === Plugin::FIELD_SCOPE_SHARED) {
            return $label;
        }
        if ($forcedScope === Plugin::FIELD_SCOPE_FORM) {
            return $formName !== '' ? $formName . ': ' . $label : $label;
        }
        $lower = strtolower($label);
        foreach ($sharedFields as $shared) {
            if (strtolower($shared) === $lower) {
                return $shared;
            }
        }
        return $formName !== '' ? $formName . ': ' . $label : $label;
    }

    /**
     * Build (definition, value) when the caller has overridden the target
     * Notion column type. Same coercion logic as `coerceValue` (which handles
     * the "column already exists with type X" path) wrapped with a fresh
     * property definition. Different from `buildDefinitionAndValue` which is
     * driven by the Elementor source-type.
     *
     * @return array{0: array<string,mixed>, 1: array<string,mixed>|null}
     */
    private static function buildDefinitionAndValueForNotionType(string $notionType, mixed $raw, bool $multiple): array
    {
        $stringValue = is_array($raw)
            ? trim(implode(', ', array_map('strval', $raw)))
            : trim((string) $raw);

        $definition = match ($notionType) {
            'email'        => ['email'        => new \stdClass()],
            'phone_number' => ['phone_number' => new \stdClass()],
            'url'          => ['url'          => new \stdClass()],
            'number'       => ['number'       => new \stdClass()],
            'date'         => ['date'         => new \stdClass()],
            'select'       => ['select'       => new \stdClass()],
            'multi_select' => ['multi_select' => new \stdClass()],
            'checkbox'     => ['checkbox'     => new \stdClass()],
            'files'        => ['files'        => new \stdClass()],
            default        => ['rich_text'    => new \stdClass()],
        };

        $value = self::coerceValue($stringValue, $notionType);
        return [$definition, $value];
    }

    /**
     * Map a source field type onto a Notion property definition + value.
     *
     * Two source vocabularies reach this switch: **Elementor**'s form field
     * types (the original caller) and **Gather Grove Forms**' native types
     * (via `NotionSyncIntegration`, which emits `$field['type']` verbatim from
     * the form schema). They overlap but are not identical, so the cases below
     * accept both spellings of the types that differ — `dropdown`/`select` and
     * `phone`/`tel`. Without the aliases a GG Forms dropdown or phone field
     * silently falls through to `default` and lands in Notion as plain
     * rich_text, losing the grouping/filtering that makes a shared database
     * useful. A per-field `column_type` override still wins over all of this.
     *
     * @return array{0: array<string,mixed>, 1: array<string,mixed>|null}
     */
    private static function buildDefinitionAndValue(string $type, mixed $raw, bool $multiple = false): array
    {
        $value = is_array($raw)
            ? trim(implode(', ', array_map('strval', $raw)))
            : trim((string) $raw);

        switch ($type) {
            case 'email':
                $def = ['email' => new \stdClass()];
                $val = ($value !== '' && is_email($value)) ? ['email' => $value] : null;
                return [$def, $val];

            // 'tel' = Elementor, 'phone' = GG Forms.
            case 'tel':
            case 'phone':
                $def = ['phone_number' => new \stdClass()];
                $val = $value !== '' ? ['phone_number' => $value] : null;
                return [$def, $val];

            case 'url':
                $def = ['url' => new \stdClass()];
                $val = ($value !== '' && filter_var($value, FILTER_VALIDATE_URL)) ? ['url' => $value] : null;
                return [$def, $val];

            case 'number':
                $def = ['number' => new \stdClass()];
                $val = is_numeric($value) ? ['number' => $value + 0] : null;
                return [$def, $val];

            case 'date':
            case 'time':
                $def = ['date' => new \stdClass()];
                $iso = self::normalizeDate($value);
                $val = $iso !== null ? ['date' => ['start' => $iso]] : null;
                return [$def, $val];

            // 'select' = Elementor, 'dropdown' = GG Forms.
            case 'select':
            case 'dropdown':
            case 'radio':
                if ($multiple || is_array($raw)) {
                    return self::buildMultiSelect($raw, $value);
                }
                $def = ['select' => new \stdClass()];
                $val = $value !== '' ? ['select' => ['name' => self::truncate($value, self::SELECT_LIMIT)]] : null;
                return [$def, $val];

            case 'checkbox':
                return self::buildMultiSelect($raw, $value);

            case 'acceptance':
                $def = ['checkbox' => new \stdClass()];
                $val = ['checkbox' => $value !== ''];
                return [$def, $val];

            case 'file':
            case 'upload':
                return self::buildFiles($raw, $value);

            default:
                $def = ['rich_text' => new \stdClass()];
                $val = $value !== '' ? self::richTextValue($value) : null;
                return [$def, $val];
        }
    }

    /**
     * @return array{0: array<string,mixed>, 1: array<string,mixed>|null}
     */
    private static function buildMultiSelect(mixed $raw, string $value): array
    {
        $def = ['multi_select' => new \stdClass()];
        $items = is_array($raw)
            ? $raw
            : ($value !== '' ? explode(',', $value) : []);
        $opts = [];
        foreach ($items as $item) {
            $opt = trim((string) $item);
            if ($opt !== '') {
                $opts[] = ['name' => self::truncate($opt, self::SELECT_LIMIT)];
            }
        }
        $val = $opts === [] ? null : ['multi_select' => $opts];
        return [$def, $val];
    }

    /**
     * @return array{0: array<string,mixed>, 1: array<string,mixed>|null}
     */
    private static function buildFiles(mixed $raw, string $value): array
    {
        $def = ['files' => new \stdClass()];
        $items = is_array($raw)
            ? $raw
            : ($value !== '' ? explode(',', $value) : []);
        $files = [];
        foreach ($items as $item) {
            $url = trim((string) $item);
            if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }
            $files[] = [
                'name'     => self::fileNameFromUrl($url),
                'type'     => 'external',
                'external' => ['url' => $url],
            ];
        }
        $val = $files === [] ? null : ['files' => $files];
        return [$def, $val];
    }

    private static function fileNameFromUrl(string $url): string
    {
        // wp_parse_url() smooths over parse_url()'s cross-version inconsistencies,
        // but this class is otherwise WordPress-free so it stays unit-testable
        // headless — same guarded shape HtmlValueRenderer uses for strip_tags().
        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- wp_parse_url() is used whenever WordPress is loaded.
        $path = function_exists('wp_parse_url') ? wp_parse_url($url, PHP_URL_PATH) : parse_url($url, PHP_URL_PATH);
        $name = is_string($path) ? rawurldecode(basename($path)) : '';
        if ($name === '') {
            $name = 'file';
        }
        return self::truncate($name, self::SELECT_LIMIT);
    }

    /** @return array<string,mixed> */
    public static function richTextValue(string $value): array
    {
        return [
            'rich_text' => [
                ['type' => 'text', 'text' => ['content' => self::truncate($value, self::TEXT_LIMIT)]],
            ],
        ];
    }

    /**
     * Coerce an arbitrary string value into a Notion property value of the given existing type.
     * Used when a column already exists in Notion with a type that may not match our preferred mapping.
     *
     * @return array<string,mixed>|null
     */
    public static function coerceValue(string $value, string $existingType): ?array
    {
        if (HtmlValueRenderer::looksLikeHtml($value)) {
            $value = HtmlValueRenderer::toPlainText($value);
        }
        $value = trim($value);
        if ($value === '' && !in_array($existingType, ['checkbox'], true)) {
            return null;
        }

        return match ($existingType) {
            'title'        => ['title' => [['type' => 'text', 'text' => ['content' => self::truncate($value, self::TEXT_LIMIT)]]]],
            'rich_text'    => self::richTextValue($value),
            // 🚨 null, NOT a rich_text fallback. A rich_text payload against an
            // `email` column is not a gentler answer — it is a shape Notion
            // rejects with a 400, which is classed permanent, so the WHOLE
            // submission is dropped and never retried. Returning null drops the
            // one value that did not fit and keeps the rest of the lead. The
            // `number` and `date` arms below always worked this way; these two
            // were the odd ones out, and `buildDefinitionAndValue` agrees with
            // the arms, not with these.
            'email'        => is_email($value) ? ['email' => self::truncate($value, self::EMAIL_LIMIT)] : null,
            'phone_number' => ['phone_number' => self::truncate($value, self::PHONE_LIMIT)],
            'url'          => filter_var($value, FILTER_VALIDATE_URL) ? ['url' => self::truncate($value, self::URL_LIMIT)] : null,
            'number'       => is_numeric($value) ? ['number' => $value + 0] : null,
            'date'         => (function () use ($value) {
                $iso = self::normalizeDate($value);
                return $iso !== null ? ['date' => ['start' => $iso]] : null;
            })(),
            'select'       => ['select' => ['name' => self::truncate($value, self::SELECT_LIMIT)]],
            'multi_select' => ['multi_select' => array_map(
                static fn(string $v): array => ['name' => self::truncate($v, self::SELECT_LIMIT)],
                array_values(array_filter(array_map('trim', explode(',', $value)), static fn(string $v): bool => $v !== ''))
            )],
            'files'        => (function () use ($value) {
                $urls = array_values(array_filter(
                    array_map('trim', explode(',', $value)),
                    static fn(string $v): bool => $v !== '' && filter_var($v, FILTER_VALIDATE_URL) !== false
                ));
                if ($urls === []) {
                    return null;
                }
                return ['files' => array_map(
                    static fn(string $url): array => [
                        'name'     => self::fileNameFromUrl($url),
                        'type'     => 'external',
                        'external' => ['url' => $url],
                    ],
                    $urls
                )];
            })(),
            'checkbox'     => ['checkbox' => $value !== '' && !in_array(strtolower($value), ['0', 'false', 'no', 'off'], true)],

            // ⚠ Everything else: skip the value, don't guess at it.
            //
            // What lands here is Notion's computed and relational types —
            // formula, rollup, created_time, created_by, last_edited_time,
            // last_edited_by, unique_id, button, verification, relation, people,
            // status. NONE of them accepts a rich_text payload; most of them
            // cannot be written by the API at all. So the old rich_text default
            // was not a lenient fallback, it was a guaranteed 400 — and a 400 is
            // permanent, so it took the entire submission with it rather than
            // the single field it could not express.
            default        => null,
        };
    }

    private static function normalizeDate(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }
        try {
            $date = new \DateTimeImmutable($value, wp_timezone());
        } catch (\Exception) {
            return null;
        }
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function truncate(string $s, int $max): string
    {
        return mb_substr($s, 0, $max);
    }
}
