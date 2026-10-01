<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read-only view into how each detected Elementor form's fields map into
 * Notion under the current configuration. Powers the Forms tab in the
 * settings UI.
 *
 * No mutation — composes existing collaborators (FormRegistry,
 * FormDefinitionResolver, DatabaseRouter, SchemaManager, ColumnRenamer)
 * and PropertyMapper to compute the same column name + type that a live
 * submission would produce. Phase C will layer per-field overrides on
 * top of this.
 */
final class FormInspector
{
    public function __construct(
        private readonly FormRegistry $registry,
        private readonly FormDefinitionResolver $definitions,
        private readonly DatabaseRouter $router,
        private readonly SchemaManager $schemaManager,
        private readonly ColumnRenamer $renamer,
    ) {
    }

    /**
     * One row per known form (from FormRegistry + FormDefinitionResolver).
     * Forms that appear in only one of the two sources still show up — the
     * missing side is filled with sensible defaults.
     *
     * @return list<array{
     *     id: string,
     *     name: string,
     *     last_seen: int,
     *     field_count: int,
     *     database_id: string,
     *     database_short: string,
     *     in_scope: bool,
     * }>
     */
    public function forms(): array
    {
        // allIncludingManual(), not all(): a form typed into the manual list has
        // by definition never submitted, so all() drops it — and the Forms tab
        // is exactly where its per-form database override is set. Leaving it out
        // defeated the entire reason allIncludingManual() exists (see its
        // docblock). The General tab already used it; this tab did not, so a
        // hand-registered form appeared in one place and not the other.
        //
        // This matters most for sites whose forms are not Elementor widgets:
        // getAllFormDefinitions() scans _elementor_data for form widgets, so a
        // custom-coded form pushing through the public API contributes nothing
        // here until it has submitted at least once.
        $registered = $this->registry->allIncludingManual();
        $defined    = $this->definitions->getAllFormDefinitions();

        $ids = array_unique(array_merge(
            array_map('strval', array_keys($registered)),
            array_map('strval', array_keys($defined))
        ));

        $out = [];
        foreach ($ids as $id) {
            $name      = (string) ($registered[$id]['name'] ?? $defined[$id]['name'] ?? $id);
            $lastSeen  = (int) ($registered[$id]['last_seen'] ?? 0);
            $fields    = (array) ($defined[$id]['fields'] ?? []);
            // With its source, so a form routed by a Sources-tab database shows
            // that database rather than the default.
            $dbId      = $this->router->resolve($id, $this->registry->sourceOf($id));
            $out[] = [
                'id'             => $id,
                'name'           => $name !== '' ? $name : $id,
                'last_seen'      => $lastSeen,
                'field_count'    => count($fields),
                'database_id'    => $dbId,
                'database_short' => $dbId !== '' ? DatabaseRouter::shortId($dbId) : '',
                'in_scope'       => $this->registry->isSynced($id),
            ];
        }

        usort($out, static fn(array $a, array $b): int => ($b['last_seen'] <=> $a['last_seen']) ?: strcmp($a['name'], $b['name']));
        return $out;
    }

    /**
     * One row per field for the given form. Computes the *effective* column
     * name + type that a live submission to this form would produce —
     * applying per-field overrides on top of the shared-fields rule and
     * column rename map. Returns `[]` for unknown forms.
     *
     * Fields with `scope=skip` overrides are included so the UI can render
     * them as "skipped" rather than disappearing entirely — the user needs
     * to see them in order to clear the override.
     *
     * @return list<array{
     *     id: string,
     *     label: string,
     *     elementor_type: string,
     *     computed_name: string,
     *     scope: 'shared'|'form-specific'|'skip',
     *     notion_type_plugin: string,
     *     notion_type_in_schema: ?string,
     *     renamed: bool,
     *     rename_from: ?string,
     *     override: array{column_name?:string, column_type?:string, scope?:string}|null,
     *     has_override: bool,
     * }>
     */
    public function fields(string $formId): array
    {
        $defined = $this->definitions->getAllFormDefinitions();
        $entry   = $defined[$formId] ?? null;
        if (!is_array($entry)) {
            return [];
        }

        $formName      = (string) ($entry['name'] ?? $formId);
        $sharedFields  = Plugin::sharedFields();
        $databaseId    = $this->router->resolve($formId);
        $schema        = $databaseId !== '' ? $this->schemaManager->getSchema($databaseId) : null;
        $existingProps = is_array($schema) ? ($schema['properties'] ?? []) : [];
        $overrides     = $this->loadOverrides($formId);

        $out = [];
        foreach ((array) ($entry['fields'] ?? []) as $fieldId => $fieldDef) {
            $fieldId  = (string) $fieldId;
            $label    = (string) ($fieldDef['label'] ?? $fieldId);
            $type     = (string) ($fieldDef['type'] ?? 'text');
            $multiple = (bool) ($fieldDef['multiple'] ?? false);

            if ($label === '' || in_array($type, Plugin::EXCLUDED_FIELD_TYPES, true)) {
                continue;
            }

            $override    = $overrides[$fieldId] ?? null;
            $hasOverride = is_array($override) && $override !== [];

            // For skip-scope fields, PropertyMapper::map returns null. Synthesize
            // a row so the UI can still surface them.
            if ($hasOverride && ($override['scope'] ?? null) === Plugin::FIELD_SCOPE_SKIP) {
                $out[] = [
                    'id'                    => $fieldId,
                    'label'                 => $label,
                    'elementor_type'        => $type,
                    'computed_name'         => '',
                    'scope'                 => 'skip',
                    'notion_type_plugin'    => '',
                    'notion_type_in_schema' => null,
                    'renamed'               => false,
                    'rename_from'           => null,
                    'override'              => $override,
                    'has_override'          => true,
                ];
                continue;
            }

            $mapped = PropertyMapper::map(
                ['id' => $fieldId, 'title' => $label, 'type' => $type, 'value' => '', 'multiple' => $multiple],
                $formName,
                $sharedFields,
                $hasOverride ? $override : null,
            );
            if ($mapped === null) {
                continue;
            }

            $pluginName  = (string) $mapped['name'];
            $renamedName = $this->renamer->applyToName($pluginName, $databaseId);
            $renamed     = $renamedName !== $pluginName;

            $pluginType  = (string) array_key_first($mapped['definition']);
            $schemaType  = isset($existingProps[$renamedName]) ? (string) $existingProps[$renamedName] : null;

            $scope = $this->resolveScope($label, $pluginName, $formName, $override);

            $out[] = [
                'id'                    => $fieldId,
                'label'                 => $label,
                'elementor_type'        => $type,
                'computed_name'         => $renamedName,
                'scope'                 => $scope,
                'notion_type_plugin'    => $pluginType,
                'notion_type_in_schema' => $schemaType,
                'renamed'               => $renamed,
                'rename_from'           => $renamed ? $pluginName : null,
                'override'              => $hasOverride ? $override : null,
                'has_override'          => $hasOverride,
            ];
        }
        return $out;
    }

    /**
     * @return array<string, array{column_name?:string, column_type?:string, scope?:string}>
     */
    private function loadOverrides(string $formId): array
    {
        $stored = get_option(Plugin::OPTION_FORM_FIELD_OVERRIDES, []);
        if (!is_array($stored)) {
            return [];
        }
        $forForm = $stored[$formId] ?? null;
        return is_array($forForm) ? $forForm : [];
    }

    /**
     * Returns field IDs on the given form whose per-field override would
     * break dedup-key matching for this form. A field "breaks dedup" when:
     *   - dedup is enabled
     *   - the field's *default* effective column name matches the dedup-key
     *     (i.e. without an override, this field IS the one populating the
     *     dedup column on this form)
     *   - the field's override changes that — scope=skip drops the value,
     *     scope=form forces a form-prefixed name, or column_name is set to
     *     something else
     *
     * Returns `[]` when dedup is disabled, no dedup-key is configured,
     * the form has no field definitions, or no overrides break alignment.
     *
     * @return list<string>
     */
    public function dedupKeyBreakers(string $formId): array
    {
        if (!(bool) get_option(Plugin::OPTION_DEDUP_ENABLED, false)) {
            return [];
        }
        $dedupKey = trim((string) get_option(Plugin::OPTION_DEDUP_KEY, Plugin::DEFAULT_DEDUP_KEY));
        if ($dedupKey === '') {
            return [];
        }

        $defined = $this->definitions->getAllFormDefinitions();
        $entry   = $defined[$formId] ?? null;
        if (!is_array($entry)) {
            return [];
        }

        $formName     = (string) ($entry['name'] ?? $formId);
        $sharedFields = Plugin::sharedFields();
        $databaseId   = $this->router->resolve($formId);
        $overrides    = $this->loadOverrides($formId);
        $dedupKeyCanonical = $this->renamer->applyToName($dedupKey, $databaseId);

        $breakers = [];
        foreach ((array) ($entry['fields'] ?? []) as $fieldId => $fieldDef) {
            $fieldId = (string) $fieldId;
            $label   = (string) ($fieldDef['label'] ?? $fieldId);
            $type    = (string) ($fieldDef['type'] ?? 'text');
            if ($label === '' || in_array($type, Plugin::EXCLUDED_FIELD_TYPES, true)) {
                continue;
            }
            $shape = ['id' => $fieldId, 'title' => $label, 'type' => $type, 'value' => '', 'multiple' => (bool) ($fieldDef['multiple'] ?? false)];

            $defaultMapped = PropertyMapper::map($shape, $formName, $sharedFields, null);
            if ($defaultMapped === null) {
                continue;
            }
            $defaultName = $this->renamer->applyToName((string) $defaultMapped['name'], $databaseId);
            if (strcasecmp($defaultName, $dedupKeyCanonical) !== 0) {
                continue;
            }

            $override = $overrides[$fieldId] ?? null;
            if (!is_array($override) || $override === []) {
                continue;
            }

            $effectiveMapped = PropertyMapper::map($shape, $formName, $sharedFields, $override);
            if ($effectiveMapped === null) {
                $breakers[] = $fieldId;
                continue;
            }
            $effectiveName = $this->renamer->applyToName((string) $effectiveMapped['name'], $databaseId);
            if (strcasecmp($effectiveName, $dedupKeyCanonical) !== 0) {
                $breakers[] = $fieldId;
            }
        }
        return $breakers;
    }

    /**
     * @param array{column_name?:string, column_type?:string, scope?:string}|null $override
     * @return 'shared'|'form-specific'|'skip'
     */
    private function resolveScope(string $label, string $pluginName, string $formName, ?array $override = null): string
    {
        $explicit = $override['scope'] ?? null;
        if ($explicit === Plugin::FIELD_SCOPE_SKIP) {
            return 'skip';
        }
        if ($explicit === Plugin::FIELD_SCOPE_SHARED) {
            return 'shared';
        }
        if ($explicit === Plugin::FIELD_SCOPE_FORM) {
            return 'form-specific';
        }
        if ($pluginName === $label) {
            return 'shared';
        }
        return 'form-specific';
    }

    /**
     * @return list<string>
     */

}
