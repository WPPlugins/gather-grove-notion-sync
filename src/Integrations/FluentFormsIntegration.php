<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Fluent Forms → Notion. Fires when an entry is inserted; resolves field
 * labels + types from the form schema for clean Notion columns.
 */
final class FluentFormsIntegration extends AbstractIntegration
{
    /** Fluent Forms element type → our normalized field type token. */
    private const TYPE_MAP = [
        'input_email'    => 'email',
        'phone'          => 'tel',
        'input_url'      => 'url',
        'input_number'   => 'number',
        'datetime'       => 'date',
        'select'         => 'select',
        'input_radio'    => 'radio',
        'input_checkbox' => 'checkbox',
        'multi_select'   => 'checkbox',
        'textarea'       => 'textarea',
    ];

    public function id(): string
    {
        return 'fluentforms';
    }

    public function label(): string
    {
        return 'Fluent Forms';
    }

    public function isAvailable(): bool
    {
        return defined('FLUENTFORM_VERSION') || function_exists('wpFluentForm');
    }

    public function register(): void
    {
        // ($entryId, $formData, $form)
        add_action('fluentform/submission_inserted', [$this, 'handle'], 20, 3);
    }

    /**
     * @param mixed $entryId  inserted entry id (unused)
     * @param mixed $formData assoc field-name => submitted value
     * @param mixed $form     form object (->id, ->title, ->form_fields JSON)
     */
    public function handle(mixed $entryId, mixed $formData, mixed $form): void
    {
        if (!is_array($formData) || !is_object($form)) {
            return;
        }

        $schema = $this->schema($form);

        $fields = [];
        foreach ($formData as $name => $value) {
            $key = (string) $name;
            if ($key === '' || in_array($key, ['_fluentform_1_fluentformnonce', '_wp_http_referer'], true)) {
                continue;
            }
            $meta     = $schema[$key] ?? ['label' => '', 'type' => 'text'];
            $title    = $meta['label'] !== '' ? $meta['label'] : $this->humanize($key);
            $value    = $this->flatten($value);
            $multiple = is_array($value);
            $fields[] = $this->field($key, $title, $meta['type'], $value, $multiple);
        }

        if ($fields === []) {
            return;
        }

        $formId   = 'fluentforms-' . (string) ($form->id ?? '0');
        $formName = (string) ($form->title ?? $formId);
        $this->push($formId, $formName, $fields);
    }

    /**
     * Recursively read the form schema into a name => {label,type} map.
     *
     * @return array<string,array{label:string,type:string}>
     */
    private function schema(object $form): array
    {
        $raw = $form->form_fields ?? '';
        $decoded = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        $this->walk($decoded['fields'] ?? $decoded, $out);
        return $out;
    }

    /**
     * @param mixed                                              $nodes
     * @param array<string,array{label:string,type:string}>     $out
     */
    private function walk(mixed $nodes, array &$out): void
    {
        if (!is_array($nodes)) {
            return;
        }
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $name = (string) ($node['attributes']['name'] ?? '');
            if ($name !== '') {
                $element = (string) ($node['element'] ?? '');
                $out[$name] = [
                    'label' => trim((string) ($node['settings']['label'] ?? '')),
                    'type'  => self::TYPE_MAP[$element] ?? 'text',
                ];
            }
            // Containers (rows/columns) nest their own fields.
            if (isset($node['columns']) && is_array($node['columns'])) {
                foreach ($node['columns'] as $column) {
                    if (is_array($column)) {
                        $this->walk($column['fields'] ?? [], $out);
                    }
                }
            }
            if (isset($node['fields']) && is_array($node['fields'])) {
                $this->walk($node['fields'], $out);
            }
        }
    }

    /** Fluent stores composite fields (name, address) as arrays — flatten to a scalar/list. */
    private function flatten(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        // Associative (name/address parts) → space-joined string; list → keep as list.
        $isList = array_is_list($value);
        if ($isList) {
            return array_values(array_filter(array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', $value), static fn(string $v): bool => $v !== ''));
        }
        $parts = array_filter(array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', $value), static fn(string $v): bool => $v !== '');
        return implode(' ', $parts);
    }
}
