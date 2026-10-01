<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Resolves which Notion database a given submission should land in.
 *
 * Order of precedence (most specific wins):
 *   1. Per-form override from OPTION_FORM_DATABASE_OVERRIDES, if set and non-empty
 *   2. Per-source override from OPTION_SOURCE_DATABASE (e.g. all WooCommerce
 *      orders → a specific database), if a source is given and mapped
 *   3. Global default from OPTION_DATABASE_ID
 *   4. Empty string (caller should treat as "no destination configured")
 */
final class DatabaseRouter
{
    public function resolve(string $formId, string $source = ''): string
    {
        $overrides = $this->overrides();
        if ($formId !== '' && isset($overrides[$formId]) && $overrides[$formId] !== '') {
            return self::sanitizeId($overrides[$formId]);
        }
        if ($source !== '') {
            $sourceOverrides = $this->sourceOverrides();
            if (isset($sourceOverrides[$source]) && $sourceOverrides[$source] !== '') {
                return self::sanitizeId($sourceOverrides[$source]);
            }
        }
        return self::sanitizeId((string) get_option(Plugin::OPTION_DATABASE_ID, ''));
    }

    /**
     * @return array<string, string>  source_id => database_id (both non-empty)
     */
    public function sourceOverrides(): array
    {
        $raw = get_option(Plugin::OPTION_SOURCE_DATABASE, []);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $source => $dbId) {
            $source = (string) $source;
            $dbId   = (string) $dbId;
            if ($source !== '' && $dbId !== '') {
                $out[$source] = $dbId;
            }
        }
        return $out;
    }

    /**
     * @return array<string, string>  form_id => database_id (both non-empty)
     */
    public function overrides(): array
    {
        $raw = get_option(Plugin::OPTION_FORM_DATABASE_OVERRIDES, []);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $formId => $dbId) {
            $formId = (string) $formId;
            $dbId   = (string) $dbId;
            if ($formId !== '' && $dbId !== '') {
                $out[$formId] = $dbId;
            }
        }
        return $out;
    }

    /**
     * A database id short enough to read, long enough to tell two apart.
     *
     * ⚠ One implementation. There were two — `abcdef12…` on one tab and
     * `abcd…wxyz` on the next — showing the SAME id to the same administrator
     * in two shapes, which reads as two different databases.
     */
    public static function shortId(string $databaseId): string
    {
        $clean = str_replace('-', '', $databaseId);

        return strlen($clean) > 8 ? substr($clean, 0, 8) . '…' : $clean;
    }

    public function defaultDatabaseId(): string
    {
        return self::sanitizeId((string) get_option(Plugin::OPTION_DATABASE_ID, ''));
    }

    /**
     * All unique database IDs across the default and overrides, in a stable order
     * (default first, then overrides as encountered). Useful for connection tests.
     *
     * @return list<string>
     */
    public function allDatabaseIds(): array
    {
        $out = [];
        $default = $this->defaultDatabaseId();
        if ($default !== '') {
            $out[] = $default;
        }
        foreach ($this->overrides() as $dbId) {
            $clean = self::sanitizeId($dbId);
            if ($clean !== '' && !in_array($clean, $out, true)) {
                $out[] = $clean;
            }
        }
        return $out;
    }

    /**
     * Every database something on this site actually writes to: the default,
     * each per-form override, AND each database chosen for a source on the
     * Sources tab. What the connection test, "Current columns in Notion" and
     * "Per-database overrides" should cover.
     *
     * ⚠ Not allDatabaseIds(). That one leaves the source routes out, and the
     * screens above used it, so a studio that sent Booking to its own Clients
     * database could never test that database, see its columns, or give it
     * its own renames. allDatabaseIds() stays as it is for the Elementor
     * backfill, which can only ever reach the default and the form overrides.
     *
     * @return list<string>
     */
    public function databasesInUse(): array
    {
        $out = $this->allDatabaseIds();
        foreach ($this->sourceOverrides() as $dbId) {
            $clean = self::sanitizeId($dbId);
            if ($clean !== '' && !in_array($clean, $out, true)) {
                $out[] = $clean;
            }
        }
        return $out;
    }

    /**
     * Cleans a Notion database ID. Handles the common paste-from-URL mistakes:
     * full URLs, trailing query params (`?v=...`), workspace prefixes, missing
     * dashes. Returns canonical UUID format (8-4-4-4-12 hex with dashes) when
     * the input contains a valid 32-char hex ID; otherwise returns the trimmed
     * original so an invalid value still surfaces as an API error rather than
     * being silently stored as garbage.
     */
    public static function sanitizeId(string $input): string
    {
        $input = trim($input);
        if ($input === '') {
            return '';
        }

        // Drop any query string or fragment first — `?v=<view id>` is on every
        // link Notion's own Copy link button produces.
        $candidate = (string) preg_replace('/[?#].*$/', '', $input);

        // If a URL was pasted, take only what comes after the last slash.
        $slash = strrpos($candidate, '/');
        if ($slash !== false) {
            $candidate = substr($candidate, $slash + 1);
        }

        $stripped = str_replace('-', '', $candidate);

        // 🚨 Anchored to the END, not to the whole segment. Notion writes the id
        // after the page title — `My-Leads-<32 hex>` — which is exactly what
        // Copy link gives you, and the old rule (strip from the first non-hex
        // character) threw the whole thing away at the `M`. The most likely
        // paste in the world was the one shape this did not accept.
        if (preg_match('/([a-fA-F0-9]{32})$/', $stripped, $match) === 1) {
            $stripped = $match[1];
            return strtolower(sprintf(
                '%s-%s-%s-%s-%s',
                substr($stripped, 0, 8),
                substr($stripped, 8, 4),
                substr($stripped, 12, 4),
                substr($stripped, 16, 4),
                substr($stripped, 20, 12)
            ));
        }
        return $input;
    }
}
