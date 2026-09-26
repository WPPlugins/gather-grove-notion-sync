<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Translates plugin-computed column names to user-chosen replacements before
 * the value is sent to Notion. Lets users rename auto-generated column names
 * (e.g. "Contact: 5e7a3b2c") into something readable ("Email") in Notion's UI,
 * then add an entry here so the plugin keeps writing to the renamed column
 * instead of creating a new (empty) one with the original name.
 *
 * Notion preserves existing data when a property is renamed in its UI, so the
 * rename is effectively retroactive — the only thing the plugin needs to do is
 * stop using the old name.
 */
final class ColumnRenamer
{
    /**
     * Global rename map — applies to all databases unless overridden per-DB.
     *
     * @return array<string, string>  old name => new name
     */
    public function getMap(): array
    {
        return self::sanitizeMap((array) get_option(Plugin::OPTION_COLUMN_RENAMES, []));
    }

    /**
     * Per-database rename overrides. Each DB gets its own old→new map, applied
     * before the global map for that DB's writes. Useful when the same auto-
     * computed column name should map to different Notion column names in
     * different databases (e.g. "Contact: Subject" → "Topic" in DB A but
     * → "Inquiry" in DB B).
     *
     * @return array<string, array<string, string>>  database_id => (old => new)
     */
    public function getPerDatabaseMap(): array
    {
        $raw = get_option(Plugin::OPTION_COLUMN_RENAMES_PER_DB, []);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $databaseId => $map) {
            $databaseId = (string) $databaseId;
            if ($databaseId === '' || !is_array($map)) {
                continue;
            }
            $sanitized = self::sanitizeMap($map);
            if ($sanitized !== []) {
                $out[$databaseId] = $sanitized;
            }
        }
        return $out;
    }

    /**
     * @return array<string, string>
     */
    public function getMapForDatabase(string $databaseId): array
    {
        $perDb = $this->getPerDatabaseMap();
        return $perDb[$databaseId] ?? [];
    }

    /**
     * Per-DB overrides are checked first; falls back to the global map; falls
     * back to the original name. Pass `null` (or omit) to apply only the global
     * map — e.g. for diagnostic test rows that don't target any specific DB.
     */
    public function applyToName(string $name, ?string $databaseId = null): string
    {
        if ($databaseId !== null && $databaseId !== '') {
            $perDb = $this->getMapForDatabase($databaseId);
            if (isset($perDb[$name])) {
                return $perDb[$name];
            }
        }
        $global = $this->getMap();
        return $global[$name] ?? $name;
    }

    /**
     * @param array<int|string, mixed> $raw
     * @return array<string, string>
     */
    private static function sanitizeMap(array $raw): array
    {
        $out = [];
        foreach ($raw as $old => $new) {
            $old = (string) $old;
            $new = (string) $new;
            if ($old !== '' && $new !== '' && $old !== $new) {
                $out[$old] = $new;
            }
        }
        return $out;
    }

    /**
     * Parse a textarea body where each non-empty line is "Old Name -> New Name".
     * Lines without "->" are skipped silently. Whitespace around either side is
     * trimmed. Self-renames (old == new) are dropped.
     *
     * @return array<string, string>
     */
    public static function parseTextarea(string $raw): array
    {
        $lines = preg_split('/\R+/', $raw) ?: [];
        $out = [];
        foreach ($lines as $line) {
            if (strpos($line, '->') === false) {
                continue;
            }
            $parts = explode('->', $line, 2);
            $old   = trim($parts[0]);
            $new   = trim($parts[1]);
            if ($old !== '' && $new !== '' && $old !== $new) {
                $out[$old] = $new;
            }
        }
        return $out;
    }

    /**
     * @param array<string, string> $map
     */
    public static function formatTextarea(array $map): string
    {
        $lines = [];
        foreach ($map as $old => $new) {
            $lines[] = ((string) $old) . ' -> ' . ((string) $new);
        }
        return implode("\n", $lines);
    }
}
