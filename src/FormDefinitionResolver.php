<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Walks Elementor's stored form definitions (in `_elementor_data` post meta) so we can
 * recover field types and labels for backfilled submissions, which only carry key+value.
 *
 * Also overlays a "snapshot" store of field structures observed at submission time —
 * captured by FormHandler on every live submission. This closes the gap for forms
 * the postmeta walker can't reach (global widgets, theme-builder locations, JSON
 * encodings the LIKE pattern misses, or pages whose `_elementor_data` doesn't yet
 * contain a freshly-edited form).
 *
 * Merge rule: the postmeta scan wins when it returns a non-empty field list.
 * Snapshots fill in forms the scan missed entirely or returned with zero fields.
 */
final class FormDefinitionResolver
{
    /**
     * The merged-definitions cache key.
     *
     * Public so QueryBudgetTest can assert that an unchanged form snapshot does
     * NOT invalidate it — the whole of the per-submission wp_postmeta rescan
     * was this transient being dropped on every write.
     */
    public const TRANSIENT_KEY = 'gather_grove_notion_sync_form_definitions';
    private const TTL_SECONDS   = 600;

    /**
     * @return array<string, array{name:string, fields: array<string, array{label:string, type:string, multiple:bool}>, source?:string}>
     *         keyed by form_id
     */
    public function getAllFormDefinitions(bool $forceRefresh = false): array
    {
        if (!$forceRefresh) {
            $cached = get_transient(self::TRANSIENT_KEY);
            if (is_array($cached)) {
                return $cached;
            }
        }

        global $wpdb;

        // ⚠ Revisions and trashed posts are excluded, and it matters more than
        // it looks: Elementor writes an `_elementor_data` blob per REVISION,
        // each 50 KB to 1 MB, and this reads every match into one PHP array.
        // A 200-page site with 20 revisions apiece was materialising hundreds of
        // megabytes to find the same handful of forms the live pages already
        // hold. The leading-wildcard LIKE cannot use an index either way, so
        // narrowing the row set is the whole of the fix.
        $rows = $wpdb->get_col(
            "SELECT pm.meta_value FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_elementor_data'
               AND p.post_type <> 'revision'
               AND p.post_status NOT IN ('trash', 'auto-draft')
               AND pm.meta_value LIKE '%\"widgetType\":\"form\"%'"
        );

        $map = [];
        foreach ($rows as $raw) {
            $data = json_decode((string) $raw, true);
            if (!is_array($data)) {
                continue;
            }
            foreach ($this->walkForForms($data) as $form) {
                $settings = (array) ($form['settings'] ?? []);
                $formId   = (string) ($settings['form_id'] ?? '');
                if ($formId === '') {
                    continue;
                }
                $formName = (string) ($settings['form_name'] ?? '');
                $fields   = [];
                foreach ((array) ($settings['form_fields'] ?? []) as $field) {
                    $key = (string) ($field['custom_id'] ?? $field['_id'] ?? '');
                    if ($key === '') {
                        continue;
                    }
                    $fields[$key] = [
                        'label'    => (string) ($field['field_label'] ?? $key),
                        'type'     => (string) ($field['field_type'] ?? 'text'),
                        'multiple' => !empty($field['allow_multiple']),
                    ];
                }
                $map[$formId] = ['name' => $formName, 'fields' => $fields, 'source' => 'elementor'];
            }
        }

        foreach ($this->loadSnapshots() as $formId => $snapshot) {
            $existing = $map[$formId] ?? null;
            if (is_array($existing) && !empty($existing['fields'])) {
                continue;
            }
            $map[$formId] = [
                'name'   => (string) ($existing['name'] ?? $snapshot['name'] ?? $formId),
                'fields' => (array) ($snapshot['fields'] ?? []),
                'source' => 'snapshot',
            ];
        }

        set_transient(self::TRANSIENT_KEY, $map, self::TTL_SECONDS);
        return $map;
    }

    public function clearCache(): void
    {
        delete_transient(self::TRANSIENT_KEY);
    }

    /**
     * Persists the field structure observed during a live submission, keyed by
     * form ID. Latest write wins per form. Clears the merged-definitions cache
     * so the new snapshot shows up immediately on the next read.
     *
     * @param list<array{id:string,title:string,type:string,multiple?:bool}> $fields
     */
    public function recordSnapshot(string $formId, string $formName, array $fields): void
    {
        if ($formId === '') {
            return;
        }

        $normalized = [];
        foreach ($fields as $f) {
            $id = (string) ($f['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $label = (string) ($f['title'] ?? $id);
            $type  = (string) ($f['type'] ?? 'text');
            $normalized[$id] = [
                'label'    => $label !== '' ? $label : $id,
                'type'     => $type !== '' ? $type : 'text',
                'multiple' => !empty($f['multiple']),
            ];
        }
        if ($normalized === []) {
            return;
        }

        $all = $this->loadSnapshots();

        // 🚨 The steady state is "this form looks exactly as it did last time",
        // and the steady state used to cost the most. clearCache() below runs on
        // EVERY submission, and normalizeFields() has just warmed that cache —
        // so each submission threw away the merged definitions and made the next
        // reader (the next submission, any admin render, any backfill chunk)
        // rebuild them from the unbounded postmeta scan above.
        //
        // Comparing first makes an unchanged form free: no option write, no
        // cache bust, no scan. A form only changes when someone edits it.
        $existing = $all[$formId]['fields'] ?? null;
        $sameName = ($all[$formId]['name'] ?? null) === ($formName !== '' ? $formName : $formId);

        if ($sameName && $existing === $normalized) {
            return;
        }

        $all[$formId] = [
            'name'        => $formName !== '' ? $formName : $formId,
            'fields'      => $normalized,
            'recorded_at' => time(),
        ];
        update_option(Plugin::OPTION_FORM_FIELD_SNAPSHOTS, $all, false);
        $this->clearCache();
    }

    /**
     * @return array<string, array{name:string, fields:array<string, array{label:string, type:string, multiple:bool}>, recorded_at?:int}>
     */
    private function loadSnapshots(): array
    {
        $raw = get_option(Plugin::OPTION_FORM_FIELD_SNAPSHOTS, []);
        return is_array($raw) ? $raw : [];
    }

    /**
     * @param array<int|string,mixed> $elements
     * @return list<array<string,mixed>>
     */
    private function walkForForms(array $elements): array
    {
        $forms = [];
        foreach ($elements as $el) {
            if (!is_array($el)) {
                continue;
            }
            if (($el['elType'] ?? '') === 'widget' && ($el['widgetType'] ?? '') === 'form') {
                $forms[] = $el;
            }
            $children = $el['elements'] ?? null;
            if (is_array($children) && $children !== []) {
                foreach ($this->walkForForms($children) as $found) {
                    $forms[] = $found;
                }
            }
        }
        return $forms;
    }
}
