<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Api;
use GatherGrove\NotionSync\Plugin;

/**
 * Shared helpers for the bundled integrations: building the normalized field
 * list, humanizing machine field names into readable Notion column labels, and
 * handing the payload to the shared syncer.
 */
abstract class AbstractIntegration implements IntegrationInterface
{
    /**
     * Build one normalized field entry.
     *
     * @return array{id:string,title:string,type:string,multiple:bool,value:mixed}
     */
    final protected function field(string $id, string $title, string $type, mixed $value, bool $multiple = false): array
    {
        return [
            'id'       => $id,
            'title'    => $title,
            'type'     => $type,
            'multiple' => $multiple,
            'value'    => $value,
        ];
    }

    /**
     * Turn a machine field name ("your-email", "first_name") into a readable
     * label ("Your Email", "First Name") for the Notion column.
     */
    final protected function humanize(string $key): string
    {
        $clean = trim(str_replace(['-', '_', '.'], ' ', $key));
        $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;
        if ($clean === '') {
            return $key;
        }
        return ucwords($clean);
    }

    /**
     * Hand a built record to the shared pipeline. `source` defaults to this
     * integration's id() so the activity log shows where each row came from.
     *
     * @param list<array{id:string,title:string,type:string,multiple:bool,value:mixed}> $fields
     * @return string  Api::record() result ('created'|'updated'|'failed'|'skipped'|'disabled')
     */
    final protected function push(string $formId, string $formName, array $fields, ?int $submittedAt = null): string
    {
        return Api::record([
            'formId'      => $formId,
            'formName'    => $formName,
            'fields'      => $fields,
            'sourceUrl'   => Plugin::refererUrl(),
            'submittedAt' => $submittedAt ?? time(),
            'source'      => $this->id(),
        ]);
    }

}
