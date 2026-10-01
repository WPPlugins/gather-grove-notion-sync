<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

final class BackfillRunner
{
    public function __construct(
        private readonly SubmissionSyncer $syncer,
        private readonly FormRegistry $formRegistry,
        private readonly FormDefinitionResolver $formDefinitions,
        private readonly DatabaseRouter $databaseRouter,
    ) {
    }

    /**
     * Whether Elementor Pro's submissions storage exists.
     *
     * Memoised for the request: processChunk() asks, and then totalCount() asks
     * again inside the same call, so every chunk paid two SHOW TABLES for an
     * answer that cannot change mid-request.
     */
    private ?bool $submissionsAvailable = null;

    public function submissionsAvailable(): bool
    {
        if ($this->submissionsAvailable !== null) {
            return $this->submissionsAvailable;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'e_submissions';
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));

        return $this->submissionsAvailable = ($found === $table);
    }

    /**
     * @param list<string> $onlyFormIds Optional whitelist; counts only matching rows.
     */
    public function totalCount(array $onlyFormIds = []): int
    {
        if (!$this->submissionsAvailable()) {
            return 0;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'e_submissions';
        if ($onlyFormIds === []) {
            return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', $table));
        }
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE FIND_IN_SET(element_id, %s)',
                $table,
                implode(',', $onlyFormIds)
            )
        );
    }

    public function syncedCount(): int
    {
        return SyncedSubmissions::count();
    }

    public function reset(): void
    {
        SyncedSubmissions::reset();
        // The pre-0.44.0 option, in case a reset lands before the v7 migration.
        delete_option(Plugin::OPTION_SYNCED_SUBMISSIONS);
        $this->formDefinitions->clearCache();
    }

    /**
     * created_at is site-local; created_at_gmt is the one that can be read
     * without knowing the site's offset, so it is the only column consulted.
     *
     * @param array<string,mixed> $row
     */
    public static function submittedAtFrom(array $row): ?int
    {
        $createdAtGmt = trim((string) ($row['created_at_gmt'] ?? ''));
        if ($createdAtGmt === '' || str_starts_with($createdAtGmt, '0000-00-00')) {
            return null;
        }
        return strtotime($createdAtGmt . ' UTC') ?: null;
    }

    /**
     * @param list<string> $onlyFormIds Optional whitelist of form IDs. When non-empty,
     *                                  the global isInScope() check is bypassed and
     *                                  only these form IDs are processed. Lets a user
     *                                  run a one-off targeted backfill (e.g. "just the
     *                                  RSVP form") without flipping the live sync mode
     *                                  to All forms.
     * @return array{
     *   processed:int, created:int, updated:int, skipped:int, failed:int,
     *   errors:list<string>, nextOffset:int, done:bool, totalKnown:int,
     * }
     */
    /**
     * Every stored value for a chunk's submissions, grouped by submission id.
     *
     * @param list<int> $submissionIds
     * @return array<int, list<array{key:string, value:string}>>
     */
    private function valuesFor(string $valuesTable, array $submissionIds): array
    {
        $submissionIds = array_values(array_filter($submissionIds, static fn(int $id): bool => $id > 0));

        if ($submissionIds === []) {
            return [];
        }

        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT submission_id, `key`, `value` FROM %i WHERE FIND_IN_SET(submission_id, %s)',
                $valuesTable,
                implode(',', $submissionIds)
            ),
            ARRAY_A
        );

        $out = [];
        foreach ((array) $rows as $row) {
            $out[(int) $row['submission_id']][] = [
                'key'   => (string) ($row['key'] ?? ''),
                'value' => (string) ($row['value'] ?? ''),
            ];
        }

        return $out;
    }

    public function processChunk(int $offset, int $limit, array $onlyFormIds = []): array
    {
        $totalKnown = $this->totalCount($onlyFormIds);

        $base = [
            'processed'  => 0,
            'created'    => 0,
            'updated'    => 0,
            'skipped'    => 0,
            'failed'     => 0,
            'errors'     => [],
            'nextOffset' => $offset,
            'done'       => true,
            'totalKnown' => $totalKnown,
        ];

        if ($this->databaseRouter->allDatabaseIds() === []) {
            $base['errors'][] = 'No Notion database configured (set a default or per-form override).';
            return $base;
        }
        if (!$this->submissionsAvailable()) {
            $base['errors'][] = 'Elementor Pro Submissions storage is not enabled.';
            return $base;
        }

        global $wpdb;
        $submissionsTable = $wpdb->prefix . 'e_submissions';
        $valuesTable      = $wpdb->prefix . 'e_submissions_values';

        if ($onlyFormIds === []) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, element_id, form_name, referer, created_at_gmt FROM %i ORDER BY id ASC LIMIT %d OFFSET %d',
                    $submissionsTable,
                    $limit,
                    $offset
                ),
                ARRAY_A
            );
        } else {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, element_id, form_name, referer, created_at_gmt FROM %i WHERE FIND_IN_SET(element_id, %s) ORDER BY id ASC LIMIT %d OFFSET %d',
                    $submissionsTable,
                    implode(',', $onlyFormIds),
                    $limit,
                    $offset
                ),
                ARRAY_A
            );
        }

        if ($wpdb->last_error !== '') {
            $base['errors'][] = 'Database error reading submissions: ' . $wpdb->last_error;
            return $base;
        }

        if (empty($rows)) {
            return $base;
        }

        // One indexed lookup for the whole chunk, against the ids in it — not a
        // megabyte-wide option read that has to be unserialised to answer 25
        // questions.
        $rowIds  = array_map(static fn(array $r): int => (int) $r['id'], $rows);
        $synced  = SyncedSubmissions::filterSynced($rowIds);
        $forms   = $this->formDefinitions->getAllFormDefinitions();
        $errors  = [];
        $counts  = ['processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];

        // ⚠ One query for every value in the chunk, then grouped in PHP. This
        // was one query PER ROW — 25 per chunk, 8 000 across a 200k backfill,
        // all of them the same shape.
        $valuesBySubmission = $this->valuesFor($valuesTable, $rowIds);

        // Form ids are collected and written once at the end rather than per
        // row. FormRegistry::record() stamps last_seen, so the value always
        // differs and update_option's no-op short-circuit never fires: re-running
        // a backfill over 10 000 already-synced rows cost 10 000 real option
        // writes to record nothing new.
        $seenForms = [];

        foreach ($rows as $row) {
            $counts['processed']++;
            $subId    = (int) $row['id'];
            // Elementor Pro stores the form widget's element id, which is the same
            // id the live path reads from Form_Record::get_form_settings('id').
            $formId   = (string) ($row['element_id'] ?? '');
            $formName = (string) ($row['form_name'] ?? '');

            if ($formId !== '') {
                $seenForms[$formId] = $formName;
            }

            if (isset($synced[$subId])) {
                $counts['skipped']++;
                continue;
            }
            if ($onlyFormIds !== []) {
                if ($formId === '' || !in_array($formId, $onlyFormIds, true)) {
                    $counts['skipped']++;
                    continue;
                }
            } elseif ($formId !== '' && !$this->formRegistry->isInScope($formId)) {
                $counts['skipped']++;
                continue;
            }

            $valueRows = $valuesBySubmission[$subId] ?? [];

            $formDef = $forms[$formId] ?? ['name' => $formName, 'fields' => []];

            $fields = [];
            foreach ((array) $valueRows as $v) {
                $key = (string) ($v['key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $def = $formDef['fields'][$key] ?? null;
                $fields[] = [
                    'id'       => $key,
                    'title'    => (string) ($def['label'] ?? $key),
                    'type'     => (string) ($def['type'] ?? 'text'),
                    'multiple' => !empty($def['multiple']),
                    'value'    => (string) ($v['value'] ?? ''),
                ];
            }

            $referer  = (string) ($row['referer'] ?? '');
            $createdAt = self::submittedAtFrom($row);

            $payload = [
                'formId'       => $formId,
                'formName'     => $formDef['name'] !== '' ? (string) $formDef['name'] : $formName,
                'fields'       => $fields,
                'sourceUrl'    => $referer !== '' ? $referer : null,
                'submittedAt'  => $createdAt,
                'source'       => 'backfill',
                'submissionId' => $subId,
            ];

            $databaseId = $this->databaseRouter->resolve($formId);
            if ($databaseId === '') {
                $counts['skipped']++;
                continue;
            }

            $result = $this->syncer->sync($databaseId, $payload);

            switch ($result) {
                case 'created':
                    $counts['created']++;
                    SyncedSubmissions::mark($subId);
                    break;
                case 'updated':
                    $counts['updated']++;
                    SyncedSubmissions::mark($subId);
                    break;
                case 'skipped':
                    $counts['skipped']++;
                    SyncedSubmissions::mark($subId);
                    break;
                case 'failed':
                default:
                    $counts['failed']++;
                    $err = $this->syncer->getLastError() ?? 'unknown error';
                    $errors[] = sprintf('Submission #%d (%s): %s', $subId, $formId !== '' ? $formId : '—', $err);
                    break;
            }
        }

        foreach ($seenForms as $seenFormId => $seenFormName) {
            $this->formRegistry->record((string) $seenFormId, (string) $seenFormName, FormRegistry::SOURCE_ELEMENTOR);
        }

        return [
            'processed'  => $counts['processed'],
            'created'    => $counts['created'],
            'updated'    => $counts['updated'],
            'skipped'    => $counts['skipped'],
            'failed'     => $counts['failed'],
            'errors'     => array_slice($errors, 0, 10),
            'nextOffset' => $offset + count($rows),
            'done'       => count($rows) < $limit,
            'totalKnown' => $totalKnown,
        ];
    }
}
