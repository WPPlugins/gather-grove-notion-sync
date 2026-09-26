<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WPForms (incl. Lite) → Notion. Fires on completed entry processing.
 */
final class WpFormsIntegration extends AbstractIntegration
{
    /** WPForms field type → our normalized field type token. */
    private const TYPE_MAP = [
        'email'      => 'email',
        'phone'      => 'tel',
        'url'        => 'url',
        'website'    => 'url',
        'number'     => 'number',
        'number-slider' => 'number',
        'date-time'  => 'date',
        'select'     => 'select',
        'radio'      => 'radio',
        'checkbox'   => 'checkbox',
        'textarea'   => 'textarea',
        'text'       => 'text',
    ];

    public function id(): string
    {
        return 'wpforms';
    }

    public function label(): string
    {
        return 'WPForms';
    }

    public function isAvailable(): bool
    {
        return function_exists('wpforms');
    }

    public function register(): void
    {
        // ($fields, $entry, $form_data, $entry_id)
        add_action('wpforms_process_complete', [$this, 'handle'], 10, 4);
    }

    /**
     * @param mixed $fields    array keyed by field id => ['name','value','type',...]
     * @param mixed $entry     raw entry (unused)
     * @param mixed $formData  ['id'=>int, 'settings'=>['form_title'=>string], ...]
     */
    public function handle(mixed $fields, mixed $entry, mixed $formData): void
    {
        if (!is_array($fields) || !is_array($formData)) {
            return;
        }

        $normalized = [];
        foreach ($fields as $key => $field) {
            if (!is_array($field)) {
                continue;
            }
            $type  = (string) ($field['type'] ?? 'text');
            $title = trim((string) ($field['name'] ?? ''));
            if ($title === '') {
                $title = $this->humanize((string) $key);
            }
            $rawValue = $field['value'] ?? '';
            $mapped   = self::TYPE_MAP[$type] ?? 'text';

            // WPForms joins multi-value fields with newlines; split them so the
            // mapper can build a multi_select.
            $multiple = false;
            $value    = $rawValue;
            if (in_array($mapped, ['checkbox', 'select', 'radio'], true) && is_string($rawValue) && str_contains($rawValue, "\n")) {
                $value    = array_values(array_filter(array_map('trim', explode("\n", $rawValue)), static fn(string $v): bool => $v !== ''));
                $multiple = true;
            }

            $normalized[] = $this->field((string) $key, $title, $mapped, $value, $multiple);
        }

        if ($normalized === []) {
            return;
        }

        $formId   = 'wpforms-' . (string) ($formData['id'] ?? '0');
        $formName = (string) ($formData['settings']['form_title'] ?? $formId);
        $this->push($formId, $formName, $normalized);
    }
}
