<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

final class FormHandler
{
    public function __construct(
        private readonly SubmissionSyncer $syncer,
        private readonly FormRegistry $formRegistry,
        private readonly DatabaseRouter $databaseRouter,
        private readonly FormDefinitionResolver $formDefinitions,
    ) {
    }

    public function register(): void
    {
        add_action('elementor_pro/forms/new_record', [$this, 'handle'], 10, 2);
    }

    public function handle(mixed $record, mixed $ajaxHandler): void
    {
        if (!is_object($record) || !method_exists($record, 'get')) {
            return;
        }

        [$formId, $formName] = $this->extractFormMeta($record);
        $this->formRegistry->record($formId, $formName, FormRegistry::SOURCE_ELEMENTOR);

        if (!$this->formRegistry->isInScope($formId)) {
            return;
        }

        $databaseId = $this->databaseRouter->resolve($formId);
        if ($databaseId === '') {
            return;
        }

        $fields = $record->get('fields');
        if (!is_array($fields)) {
            return;
        }

        $normalized = $this->normalizeFields($fields, $formId);
        $this->formDefinitions->recordSnapshot($formId, $formName, $normalized);

        $payload = [
            'formId'      => $formId,
            'formName'    => $formName,
            'fields'      => $normalized,
            'sourceUrl'   => Plugin::refererUrl(),
            'submittedAt' => time(),
            'source'      => 'live',
            // Elementor's own id for this submission, so the syncer can mark
            // it pushed (now, or when a queued retry succeeds) and a later
            // backfill skips it instead of creating a second Notion row.
            'elementorSubmissionId' => SyncedSubmissions::latestUnsyncedElementorId($formId),
        ];

        $this->syncer->sync($databaseId, $payload);
    }

    /**
     * @return array{0:string, 1:string}
     */
    private function extractFormMeta(object $record): array
    {
        $formId   = '';
        $formName = '';

        if (method_exists($record, 'get_form_settings')) {
            $formId   = (string) ($record->get_form_settings('id') ?? '');
            $formName = (string) ($record->get_form_settings('form_name') ?? '');
        }

        if ($formId === '' && method_exists($record, 'get')) {
            $form = $record->get('form');
            if (is_array($form)) {
                $formId   = $formId !== '' ? $formId : (string) ($form['id'] ?? '');
                $formName = $formName !== '' ? $formName : (string) ($form['name'] ?? '');
            }
        }

        if ($formName === '') {
            $formName = $formId;
        }
        return [$formId, $formName];
    }

    /**
     * @param array<int|string, mixed> $fields
     * @return list<array<string,mixed>>
     */
    private function normalizeFields(array $fields, string $formId): array
    {
        $defs = [];
        if ($formId !== '') {
            $all  = $this->formDefinitions->getAllFormDefinitions();
            $defs = (array) ($all[$formId]['fields'] ?? []);
        }

        $out = [];
        foreach ($fields as $key => $field) {
            if (!is_array($field)) {
                continue;
            }
            $id = (string) ($field['id'] ?? $key);
            $out[] = [
                'id'       => $id,
                'title'    => (string) ($field['title'] ?? ''),
                'type'     => (string) ($field['type'] ?? 'text'),
                'multiple' => !empty($defs[$id]['multiple']),
                'value'    => $field['value'] ?? '',
            ];
        }
        return $out;
    }

}
