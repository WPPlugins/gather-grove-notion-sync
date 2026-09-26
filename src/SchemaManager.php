<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

final class SchemaManager
{
    public function __construct(private readonly NotionClient $client)
    {
    }

    /**
     * @return array{titleProperty:?string, properties:array<string,string>}|null
     */
    public function getSchema(string $databaseId): ?array
    {
        if ($databaseId === '') {
            return null;
        }

        $cached = $this->cachedSchema($databaseId);

        return $cached ?? $this->refresh($databaseId);
    }

    /**
     * The cached schema, or null — never a Notion round-trip.
     *
     * 🚨 For render paths. `renderCurrentColumns()` calls getSchema() in a loop
     * over every configured database, so on a cache miss the Setup tab made one
     * blocking Notion GET per database, serially, at a 15s timeout with one
     * retry. Five per-form overrides and a slow Notion is two and a half minutes
     * to draw a settings page — and it happened on the first admin load after
     * each hourly TTL lapse, so it looked random.
     *
     * The card's own copy already tells the reader this list comes from the
     * cache and to use Refresh schema to refetch, which is the honest contract:
     * a settings screen reports what is known, it does not go and find out.
     *
     * @return array{titleProperty:?string, properties:array<string,string>}|null
     */
    public function cachedSchema(string $databaseId): ?array
    {
        if ($databaseId === '') {
            return null;
        }

        $cached = get_transient($this->cacheKey($databaseId));

        return is_array($cached) && isset($cached['properties']) ? $cached : null;
    }

    /**
     * @return array{titleProperty:?string, properties:array<string,string>}|null
     */
    public function refresh(string $databaseId): ?array
    {
        if ($databaseId === '') {
            return null;
        }

        $raw = $this->client->getDatabase($databaseId);
        if ($raw === null) {
            return null;
        }

        $title = null;
        $props = [];
        foreach ((array) ($raw['properties'] ?? []) as $name => $meta) {
            $type = (string) ($meta['type'] ?? '');
            if ($type === 'title') {
                $title = (string) $name;
            }
            $props[(string) $name] = $type;
        }

        $schema = ['titleProperty' => $title, 'properties' => $props];
        set_transient($this->cacheKey($databaseId), $schema, HOUR_IN_SECONDS);
        return $schema;
    }

    /**
     * Add any properties from $definitions that are missing from the live schema.
     *
     * @param array<string, array<string,mixed>> $definitions name => Notion property config
     */
    public function ensureProperties(string $databaseId, array $definitions): void
    {
        if ($databaseId === '' || $definitions === []) {
            return;
        }

        $schema = $this->getSchema($databaseId);
        if ($schema === null) {
            return;
        }

        $missing = [];
        foreach ($definitions as $name => $def) {
            if (!array_key_exists($name, $schema['properties'])) {
                $missing[$name] = $def;
            }
        }
        if ($missing === []) {
            return;
        }

        $ok = $this->client->updateDatabase($databaseId, ['properties' => $missing]);
        if (!$ok) {
            return;
        }

        // Re-read the schema from Notion rather than trusting an optimistic
        // local update. Closes a cache-staleness window where the page-create
        // step would otherwise send values for columns the cache *thought*
        // existed (or miss columns the PATCH actually applied under a
        // slightly-different name). Costs one extra GET on the rare paths
        // that add columns; no-op on the common steady-state path.
        if ($this->refresh($databaseId) !== null) {
            return;
        }

        foreach ($missing as $name => $def) {
            $type = (string) array_key_first($def);
            $schema['properties'][$name] = $type;
        }
        set_transient($this->cacheKey($databaseId), $schema, HOUR_IN_SECONDS);
    }

    public function clearCache(string $databaseId): void
    {
        if ($databaseId === '') {
            return;
        }
        delete_transient($this->cacheKey($databaseId));
    }

    public function getLastError(): ?string
    {
        return $this->client->getLastError();
    }

    private function cacheKey(string $databaseId): string
    {
        // WP transient names are limited to 172 chars; hashing keeps us well under.
        return Plugin::TRANSIENT_SCHEMA . '_' . md5($databaseId);
    }
}
