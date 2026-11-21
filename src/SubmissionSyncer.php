<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\Core\Async\JobRunner;

final class SubmissionSyncer
{
    /**
     * In-process cache of pages created during this request, keyed by
     * databaseId => dedupValue => pageId. Defends against Notion's eventual
     * consistency: when backfill processes 25 submissions per chunk and two
     * share the same email, the second submission's queryDatabase call may
     * not yet see the page the first one just created (Notion's query API
     * isn't real-time consistent), causing duplicate rows. This cache lets
     * tryDedup find the just-created page without a Notion round-trip.
     *
     * @var array<string, array<string, string>>
     */
    private array $recentlyCreated = [];

    public function __construct(
        private readonly NotionClient $client,
        private readonly SchemaManager $schemaManager,
        private readonly Logger $logger,
        private readonly ColumnRenamer $columnRenamer,
        private readonly ?SyncHealth $health = null,
    ) {
    }

    /**
     * Re-attempt a sync for a row pulled off the retry queue. Skips re-enqueue
     * on failure (the queue itself decides whether to back off or mark dead).
     *
     * @param array<string,mixed> $payload
     * @return 'created'|'updated'|'failed'|'skipped'
     */
    public function syncFromQueue(string $databaseId, array $payload): string
    {
        return $this->rememberElementorSubmission($payload, $this->doSync($databaseId, $payload, false));
    }

    /**
     * Marks the Elementor submission a live payload came from as pushed, once
     * Notion has it.
     *
     * 🚨 Until 0.56.1 only the backfill marked anything (audit 2026-11 H5):
     * every submission that had already synced live was pushed again by the
     * first backfill, a duplicate row each (or, with merging on, a second
     * count and a second transcript). Marked here, in the one place both the
     * live write and its queued retry pass through.
     *
     * ⚠ `elementorSubmissionId`, never `submissionId`: other sources pass
     * their own local ids there (see Api), and marking those would make the
     * backfill skip unrelated Elementor rows.
     *
     * @param array<string,mixed> $payload
     * @param 'created'|'updated'|'failed'|'skipped' $result
     * @return 'created'|'updated'|'failed'|'skipped'
     */
    private function rememberElementorSubmission(array $payload, string $result): string
    {
        $id = (int) ($payload['elementorSubmissionId'] ?? 0);

        if ($id > 0 && in_array($result, ['created', 'updated', 'skipped'], true)) {
            SyncedSubmissions::mark($id);
        }

        return $result;
    }

    public function getLastError(): ?string
    {
        return $this->client->getLastError();
    }

    /**
     * True when the last failure cannot succeed on a retry (not connected, bad
     * request, revoked token). Plugin::boot()'s retry handler reads this to
     * avoid burning the backoff ladder on a job that is guaranteed to fail.
     */
    public function lastErrorIsPermanent(): bool
    {
        return $this->client->lastErrorIsPermanent();
    }

    /**
     * Remember a page this request created, under the key it was matched on,
     * so a second write for the same person in the same request finds it
     * without asking Notion (whose query index lags a fresh create).
     *
     * ⚠ Keyed by the EFFECTIVE match column, not the site-wide dedup setting.
     * This used to return early whenever site dedup was off, so a caller that
     * names its own match column (an upsert, a Booking client, a WooCommerce
     * order) got no protection at all: a WooCommerce checkout and the status
     * change that follows it in the same request made two rows.
     *
     * @param array<string,string> $rawByName
     */
    private function rememberCreated(string $databaseId, string $key, array $rawByName, string $pageId): void
    {
        if ($key === '') {
            return;
        }
        $value = (string) ($rawByName[$key] ?? '');
        if ($value === '') {
            return;
        }
        $this->recentlyCreated[$databaseId][$key . "\0" . $value] = $pageId;
    }

    /**
     * The column a write matches an existing row on, rename map applied, or ''
     * when it should not match at all.
     *
     * A caller-named key wins over the site-wide switch: that switch is about
     * whether two form submissions merge, and has no say over a caller that
     * identifies its own row.
     */
    private function effectiveDedupKey(string $databaseId, string $dedupKey): string
    {
        if ($dedupKey !== '') {
            $key = $dedupKey;
        } else {
            if (!(bool) get_option(Plugin::OPTION_DEDUP_ENABLED, false)) {
                return '';
            }
            $key = trim((string) get_option(Plugin::OPTION_DEDUP_KEY, Plugin::DEFAULT_DEDUP_KEY));
        }

        if ($key === '') {
            return '';
        }

        // Apply rename map so users who renamed e.g. Email → Contact Email don't have to
        // also remember to update the dedup key field manually.
        return $this->columnRenamer->applyToName($key, $databaseId);
    }

    /**
     * @param array{
     *   formId?: string,
     *   formName?: string,
     *   fields?: list<array<string,mixed>>,
     *   sourceUrl?: ?string,
     *   submittedAt?: ?int,
     *   source?: string,
     *   submissionId?: ?int,
     * } $payload
     * @return 'created'|'updated'|'failed'|'skipped'
     */
    public function sync(string $databaseId, array $payload): string
    {
        return $this->rememberElementorSubmission($payload, $this->doSync($databaseId, $payload, true));
    }

    /**
     * @param array<string,mixed> $payload
     * @return 'created'|'updated'|'failed'|'skipped'
     */
    private function doSync(string $databaseId, array $payload, bool $allowEnqueue): string
    {
        if ($databaseId === '') {
            return 'failed';
        }

        $formId      = (string) ($payload['formId'] ?? '');
        $formName    = (string) ($payload['formName'] ?? '');
        $fields      = (array) ($payload['fields'] ?? []);
        $sourceUrl   = isset($payload['sourceUrl']) ? (string) $payload['sourceUrl'] : null;
        if ($sourceUrl === '') {
            $sourceUrl = null;
        }
        $submittedAt = self::normalizeSubmittedAt($payload['submittedAt'] ?? null);

        // An upsert names the column it matches on; a form submission uses the
        // site-wide dedup setting. Both go through the same pipeline — see
        // Api::upsert_row().
        $dedupKey = isset($payload['dedupKey']) ? trim((string) $payload['dedupKey']) : '';

        // A caller that knows which of ITS fields identifies the row names the
        // field, not the column: the column's name depends on this site's
        // shared-fields list and form prefix (`Email` or `Gather Grove Booking:
        // Email`), which the caller cannot know. Resolved in the mapping loop.
        $matchField = isset($payload['matchField']) ? trim((string) $payload['matchField']) : '';

        // An upsert is a PROJECTION of current state, not an event that
        // happened. Two things follow, and both are why it cannot just be a
        // submission with a flag on top:
        //
        //  - every column is written bare, never `{form}: {column}`. A caller
        //    projecting a row names the columns it means; the form-name prefix
        //    exists to stop two forms colliding, and there is no form here.
        //  - no page-body transcript. Appending "Stage: Member" on every pass
        //    would grow a page body forever for a value that simply changed.
        $isUpsert = ($payload['upsert'] ?? false) === true;

        $schema       = $this->schemaManager->getSchema($databaseId);
        $existing     = $schema['properties'] ?? [];
        $sharedFields = Plugin::sharedFields();
        $formOverrides = $this->loadFormFieldOverrides($formId);

        $definitions = [];
        $values      = [];
        $rawByName   = [];

        foreach ($fields as $field) {
            $field    = (array) $field;
            $fieldId  = (string) ($field['id'] ?? '');
            $override = $fieldId !== '' ? ($formOverrides[$fieldId] ?? null) : null;

            if ($isUpsert) {
                $override = ['scope' => Plugin::FIELD_SCOPE_SHARED];
            }

            $mapped = PropertyMapper::map($field, $formName, $sharedFields, $override);
            if ($mapped === null) {
                continue;
            }

            if ($dedupKey === '' && $matchField !== '' && $fieldId === $matchField) {
                $dedupKey = $mapped['name'];
            }

            $name      = $this->columnRenamer->applyToName($mapped['name'], $databaseId);
            $rawString = $this->fieldRawString($field);
            $rawByName[$name] = $rawString;

            $existingType = $existing[$name] ?? null;
            if ($existingType === null) {
                $definitions[$name] = $mapped['definition'];
                if ($mapped['value'] !== null) {
                    $values[$name] = $mapped['value'];
                }
            } elseif ($existingType !== 'title') {
                $coerced = PropertyMapper::coerceValue($rawString, $existingType);
                if ($coerced !== null) {
                    $values[$name] = $coerced;
                }
            }
        }

        $this->addSystemColumns($definitions, $values, $existing, $databaseId, $formId, $formName, $sourceUrl, $submittedAt);

        $this->schemaManager->ensureProperties($databaseId, $definitions);
        $schemaAfter   = $this->schemaManager->getSchema($databaseId);
        $titleProperty = $schemaAfter['titleProperty'] ?? null;

        $logBlocks = $isUpsert ? [] : $this->buildLogBlocks($formName, $fields, $sourceUrl, $submittedAt, $formOverrides);

        $result = null;
        $pageId = null;

        // The title is built BEFORE dedup, not inside the create branch, because
        // the update path may need it: a row whose title still carries the epoch
        // stamp gets restamped (see applyUpdate). applyUpdate drops it again in
        // the ordinary case, which is what preserves "first contact".
        //
        // An upsert's caller names its row (a member's name); that is the title,
        // and the form name stays the stable source label it is everywhere else.
        $upsertTitle = $isUpsert ? trim((string) ($payload['title'] ?? '')) : '';
        if ($titleProperty !== null) {
            $title = $upsertTitle !== '' ? $upsertTitle : $this->buildTitle($formName, $submittedAt);
            $values[$titleProperty] = [
                'title' => [['type' => 'text', 'text' => ['content' => $title]]],
            ];
        }

        $matchKey = $this->effectiveDedupKey($databaseId, $dedupKey);
        $dedup    = $this->tryDedup($databaseId, $values, $rawByName, $schemaAfter, $logBlocks, $formName, $matchKey);
        if ($dedup['action'] === 'updated') {
            $result = 'updated';
            $pageId = $dedup['pageId'];
            if (($dedup['bodyOk'] ?? true) === false) {
                $this->recordBodyFailure($formId, $formName, (string) $pageId, $payload);
            }
        } elseif ($dedup['action'] === 'failed') {
            $result = 'failed';
        } else {
            if ($values === []) {
                $result = 'skipped';
            } else {
                $createdId = $this->client->createPage($databaseId, $values);
                if ($createdId === null) {
                    $result = 'failed';
                } else {
                    $result = 'created';
                    $pageId = $createdId;
                    $this->rememberCreated($databaseId, $matchKey, $rawByName, $pageId);
                    if ($logBlocks !== [] && !$this->client->appendBlocks($pageId, $logBlocks)) {
                        $this->recordBodyFailure($formId, $formName, $pageId, $payload);
                    }
                }
            }
        }

        // 🚨 A 400 means the payload and the database's schema disagree, and the
        // schema we built the payload from is cached for an hour. Someone
        // deleting a column in Notion would otherwise cost every submission
        // until that hour lapsed or an admin happened to click Refresh schema —
        // silently, since a 400 is permanent and so never retried. Dropping the
        // cache here means the next write rebuilds against what Notion actually
        // has, so the damage is one submission rather than an hour of them.
        if ($result === 'failed' && $this->client->lastStatus() === 400) {
            $this->schemaManager->clearCache($databaseId);
        }

        if ($result !== 'skipped') {
            $this->logger->record([
                'form_id'        => $formId,
                'form_name'      => $formName,
                'submission_id'  => isset($payload['submissionId']) ? (int) $payload['submissionId'] : null,
                'action'         => $result,
                'notion_page_id' => $pageId ?? '',
                'error'          => $result === 'failed' ? $this->client->getLastError() : null,
                'source'         => (string) ($payload['source'] ?? 'live'),
            ]);
        }

        // The Activity log alone is not enough: nobody reads it. SyncHealth turns
        // a run of failures into an email, an admin notice and a Site Health
        // result, and clears them on the next success.
        $this->health?->note($result, $this->client);

        // On a live-path failure, hand the submission to the core async retry
        // layer. JobRunner re-runs Plugin::RETRY_HOOK with backoff and parks the
        // job in the dead-letter log once attempts are exhausted (see
        // Plugin::boot()). Retry re-attempts call doSync() with $allowEnqueue =
        // false, so a failed retry doesn't re-enqueue here — it throws, and
        // JobRunner owns the backoff decision.
        //
        // ...but ONLY for failures a retry could plausibly fix. A site with no
        // Notion connection fails identically on every attempt, so enqueueing
        // meant five scheduled actions and a dead letter PER SUBMISSION, for a
        // condition no amount of waiting resolves. gathergrove.io accumulated
        // 132 dead letters and 1000 log rows that way, all of them the same
        // "not configured" error. The failure is still logged above; it just
        // stops manufacturing queue work.
        //
        // A backfill failure is NOT enqueued either: the backfill leaves a failed
        // submission unmarked so the next run pushes it again, and a queued
        // retry that then succeeds would create the page a second time. The
        // backfill result already reports the failure; re-running it is the retry.
        $source = (string) ($payload['source'] ?? 'live');
        if ($result === 'failed' && $allowEnqueue && $source !== 'backfill' && !$this->client->lastErrorIsPermanent()) {
            JobRunner::enqueue(Plugin::RETRY_HOOK, [$databaseId, $payload]);
        }

        return $result;
    }

    /**
     * @param array<string,mixed> $field
     */
    private function fieldRawString(array $field): string
    {
        $raw = $field['value'] ?? '';
        if (is_array($raw)) {
            return trim(implode(', ', array_map('strval', $raw)));
        }
        return trim((string) $raw);
    }

    /**
     * @param array<string, array<string,mixed>> $definitions
     * @param array<string, array<string,mixed>> $values
     * @param array<string, string>              $existing
     */
    private function addSystemColumns(
        array &$definitions,
        array &$values,
        array $existing,
        string $databaseId,
        string $formId,
        string $formName,
        ?string $sourceUrl,
        int $submittedAt
    ): void {
        $isoStamp = gmdate('Y-m-d\TH:i:s\Z', $submittedAt);

        // 'raw' is what the value MEANS as a string, for the case where the
        // column in Notion is no longer the type this plugin created it as.
        $columns = [
            Plugin::SYS_FORM_NAME        => [
                'type' => 'rich_text',
                'def'  => ['rich_text' => new \stdClass()],
                'val'  => $formName !== '' ? PropertyMapper::richTextValue($formName) : null,
                'raw'  => $formName,
            ],
            Plugin::SYS_FORM_ID          => [
                'type' => 'rich_text',
                'def'  => ['rich_text' => new \stdClass()],
                'val'  => $formId !== '' ? PropertyMapper::richTextValue($formId) : null,
                'raw'  => $formId,
            ],
            Plugin::SYS_SUBMITTED_AT     => [
                'type' => 'date',
                'def'  => ['date' => new \stdClass()],
                'val'  => ['date' => ['start' => $isoStamp]],
                'raw'  => $isoStamp,
            ],
            Plugin::SYS_SOURCE_URL       => [
                'type' => 'url',
                'def'  => ['url' => new \stdClass()],
                'val'  => $sourceUrl !== null ? ['url' => $sourceUrl] : null,
                'raw'  => $sourceUrl ?? '',
            ],
            Plugin::SYS_FORMS_SUBMITTED  => [
                'type' => 'multi_select',
                'def'  => ['multi_select' => new \stdClass()],
                'val'  => $formName !== '' ? ['multi_select' => [['name' => mb_substr($formName, 0, 100)]]] : null,
                'raw'  => $formName,
            ],
            Plugin::SYS_SUBMISSION_COUNT => [
                'type' => 'number',
                'def'  => ['number' => new \stdClass()],
                'val'  => ['number' => 1],
                'raw'  => '1',
            ],
            Plugin::SYS_FIRST_SUBMITTED  => [
                'type' => 'date',
                'def'  => ['date' => new \stdClass()],
                'val'  => ['date' => ['start' => $isoStamp]],
                'raw'  => $isoStamp,
            ],
        ];

        foreach ($columns as $rawName => $payload) {
            $name = $this->columnRenamer->applyToName((string) $rawName, $databaseId);

            if (!isset($existing[$name])) {
                $definitions[$name] = $payload['def'];

                if ($payload['val'] !== null) {
                    $values[$name] = $payload['val'];
                }

                continue;
            }

            $existingType = (string) ($existing[$name]['type'] ?? '');

            // 🚨 The column exists but is no longer the type we made it. Sending
            // the fixed shape anyway is a 400, and a 400 is classed permanent —
            // so ONE retyped column (someone changes `Source URL` to Text in
            // Notion's own UI) would silently drop every submission from then
            // on, forever, with only an activity-log row to show for it.
            //
            // Field columns have always coerced here (see doSync); the system
            // columns did not, which is the whole of this bug.
            if ($existingType !== '' && $existingType !== $payload['type']) {
                $coerced = $payload['raw'] !== ''
                    ? PropertyMapper::coerceValue((string) $payload['raw'], $existingType)
                    : null;

                if ($coerced !== null) {
                    $values[$name] = $coerced;
                }

                continue;
            }

            if ($payload['val'] !== null) {
                $values[$name] = $payload['val'];
            }
        }
    }

    /**
     * The earliest timestamp this plugin will believe.
     *
     * WordPress itself is younger than 2003 and Elementor Pro's submissions
     * storage younger than 2019, so nothing legitimate can predate this. It
     * exists to catch values that are not timestamps at all — see
     * {@see normalizeSubmittedAt()}.
     */
    private const EARLIEST_PLAUSIBLE = 946684800; // 2000-01-01T00:00:00Z

    /**
     * How far ahead of now a submission may claim to be, before it is nonsense.
     *
     * A day, which absorbs clock skew between a caller's server and this one
     * without accepting a date that was never a timestamp. Written out rather
     * than using DAY_IN_SECONDS so this class stays loadable without WordPress.
     */
    private const FUTURE_TOLERANCE = 86400;

    /**
     * Read `submittedAt` from a caller's payload.
     *
     * 🚨 **This is the bug that put 1969 in a customer's Notion database.**
     * `submittedAt` was read as `(int) $payload['submittedAt']`, and PHP casts a
     * leading-numeric string to the number it starts with — so a caller passing
     * the most natural thing in the world for a date field:
     *
     *     'submittedAt' => '2024-05-01T10:00:00Z'
     *
     * became the integer **2024**, i.e. 2024 seconds past the epoch:
     * 1970-01-01 00:33:44 UTC. Every page title and every First Submitted on
     * that site read 1969-12-31. The old `<= 0` guard could not see it, because
     * 2024 is a perfectly positive number.
     *
     * `Api::record()` normalises `fields` and `source` defensively and has done
     * for a long time; `submittedAt` was simply never included, and the
     * docblock's `?int` was documentation rather than enforcement. Every
     * ingress that is not Elementor — the REST webhook,
     * `gather_grove_notion_record()`, the action — hands this value straight in
     * from outside.
     *
     * So: a real integer is trusted; a string is PARSED rather than cast,
     * because a caller who sends a date string means the date, and recovering it
     * is better than discarding it; and anything that lands outside the
     * plausible window falls back to now, which is the only honest answer when
     * the value cannot be read.
     */
    public static function normalizeSubmittedAt(mixed $raw): int
    {
        $now = time();

        if (is_int($raw) || is_float($raw)) {
            $stamp = (int) $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $trimmed = trim($raw);

            // A string of digits IS a unix timestamp — some callers send it that
            // way, and ctype_digit tells it apart from a date that merely starts
            // with digits, which is the whole of this bug.
            if (ctype_digit(ltrim($trimmed, '-'))) {
                $stamp = (int) $trimmed;
            } else {
                try {
                    $stamp = (new \DateTimeImmutable($trimmed, wp_timezone()))->getTimestamp();
                } catch (\Exception) {
                    return $now;
                }
            }
        } else {
            return $now;
        }

        if ($stamp < self::EARLIEST_PLAUSIBLE || $stamp > $now + self::FUTURE_TOLERANCE) {
            return $now;
        }

        return $stamp;
    }

    /**
     * Is a stored First Submitted value one this plugin should refuse to keep?
     *
     * ⚠ The dedup rule is that First Submitted is never overwritten — the first
     * contact is the point of it. This is the one exception: a date before 2000
     * is not a first contact, it is the cast bug above written into a customer's
     * database, and preserving it would preserve it forever, since a row only
     * gets updated and never re-created.
     */
    public static function isImplausibleStamp(?string $iso): bool
    {
        if ($iso === null || $iso === '') {
            return false;
        }

        try {
            return (new \DateTimeImmutable($iso))->getTimestamp() < self::EARLIEST_PLAUSIBLE;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * The plain text of a Notion page's title property, or null.
     *
     * @param array<string,mixed> $page
     */
    private static function pageTitleText(array $page, ?string $titleProperty): ?string
    {
        if ($titleProperty === null) {
            return null;
        }

        $parts = $page['properties'][$titleProperty]['title'] ?? null;

        if (!is_array($parts)) {
            return null;
        }

        $text = '';
        foreach ($parts as $part) {
            if (is_array($part)) {
                $text .= (string) ($part['plain_text'] ?? ($part['text']['content'] ?? ''));
            }
        }

        return $text !== '' ? $text : null;
    }

    /**
     * Does this title still look like one WE generated, carrying a broken stamp?
     *
     * ⚠ Both halves matter. {@see buildTitle()} writes `{label} — {Y-m-d H:i}`,
     * so the trailing stamp is the signature of a title nobody has touched. A
     * studio that renamed a row to "Ada — first enquiry" owns that name, and it
     * is left alone even though the date beside it is wrong.
     */
    private static function titleCarriesImplausibleStamp(string $title): bool
    {
        if (preg_match('/ — (\d{4})-\d{2}-\d{2} \d{2}:\d{2}$/u', $title, $m) !== 1) {
            return false;
        }

        return (int) $m[1] < 2000;
    }

    /**
     * Note a repaired row in the activity log.
     *
     * Worth a row precisely because the sync otherwise looks like an ordinary
     * update: without this, a studio would see dates silently change and have
     * nothing to explain it.
     */
    private function recordDateRepair(string $pageId, string $formName, string $storedFirst, bool $titleToo): void
    {
        $this->logger->record([
            'form_id'        => '',
            'form_name'      => $formName,
            'submission_id'  => null,
            'action'         => 'date_repaired',
            'notion_page_id' => $pageId,
            'error'          => sprintf(
                'First Submitted was %s, which cannot be a first contact; restamped from the submission%s.',
                $storedFirst,
                $titleToo ? ' (and the page title with it)' : ''
            ),
            'source'         => 'system',
        ]);
    }

    private function buildTitle(string $formName, int $submittedAt): string
    {
        $stamp = function_exists('wp_date') ? wp_date('Y-m-d H:i', $submittedAt) : gmdate('Y-m-d H:i', $submittedAt);
        $label = $formName !== '' ? $formName : 'Submission';
        return $label . ' — ' . $stamp;
    }

    /**
     * Returns the per-field override map for a given form, or `[]` if none
     * are configured. Pulled per-doSync rather than cached on the instance
     * so live edits in the settings UI take effect immediately on the next
     * submission.
     *
     * @return array<string, array{column_name?:string, column_type?:string, scope?:string}>
     */
    private function loadFormFieldOverrides(string $formId): array
    {
        if ($formId === '') {
            return [];
        }
        $stored = get_option(Plugin::OPTION_FORM_FIELD_OVERRIDES, []);
        if (!is_array($stored)) {
            return [];
        }
        $forForm = $stored[$formId] ?? null;
        return is_array($forForm) ? $forForm : [];
    }

    /**
     * @return list<string>
     */

    /**
     * @param array<string, array<string,mixed>> $values
     * @param array<string, string>              $rawByName
     * @param array{titleProperty:?string, properties:array<string,string>}|null $schema
     * @param list<array<string,mixed>>          $logBlocks
     * @return array{action:'updated'|'failed'|'no_match', pageId:?string}
     */
    private function tryDedup(
        string $databaseId,
        array $values,
        array $rawByName,
        ?array $schema,
        array $logBlocks,
        string $formName,
        string $key = ''
    ): array {
        $noMatch = ['action' => 'no_match', 'pageId' => null];

        // $key is already resolved by effectiveDedupKey(): '' means this write
        // does not match (site dedup off and the caller named no column).
        if ($schema === null || $key === '') {
            return $noMatch;
        }
        $columnType = $schema['properties'][$key] ?? null;
        if ($columnType === null) {
            return $noMatch;
        }
        $value = $rawByName[$key] ?? '';
        if ($value === '') {
            return $noMatch;
        }
        $filter = self::buildDedupFilter($key, $columnType, $value);
        if ($filter === null) {
            return $noMatch;
        }

        // Check the in-process recently-created cache before round-tripping to Notion.
        // Defends against eventual-consistency duplicates within a single backfill chunk.
        $matchedPageId = $this->recentlyCreated[$databaseId][$key . "\0" . $value] ?? null;
        if ($matchedPageId === null) {
            $matches = $this->client->queryDatabase($databaseId, $filter);

            // 🚨 null means the query failed, not that nobody matched. Falling
            // through to "create" here is how a 502 on the query endpoint
            // produced a SECOND page for a person who already had one — while
            // reporting 'created', so nothing looked wrong. Fail instead, so
            // the write is retried against a working Notion rather than
            // duplicated against a broken one.
            if ($matches === null) {
                return ['action' => 'failed'];
            }

            if ($matches === []) {
                return $noMatch;
            }
            // Multi-row dedup conflict. Log a warning with all matched page IDs so the
            // user can audit and merge in Notion. We still proceed with the first match
            // (preserving prior behavior) — refusing to write would lose the submission.
            if (count($matches) > 1) {
                $this->recordConflict($databaseId, $key, $value, $matches, $formName);
            }
            $matchedPageId = $matches[0];
        }

        // Aggregation-aware merge for the new system columns. Notion's PATCH replaces
        // multi-select values rather than appending, so we have to fetch the current
        // values and compute the union ourselves. Same idea for incrementing the count.
        $existingPage   = $this->client->getPage($matchedPageId);
        $formsKey       = $this->columnRenamer->applyToName(Plugin::SYS_FORMS_SUBMITTED, $databaseId);
        $countKey       = $this->columnRenamer->applyToName(Plugin::SYS_SUBMISSION_COUNT, $databaseId);
        $firstStampKey  = $this->columnRenamer->applyToName(Plugin::SYS_FIRST_SUBMITTED, $databaseId);

        // If the page could not be read, the aggregate cannot be computed — an
        // update built from empty defaults would overwrite Forms Submitted with
        // this one form and reset Submission Count to 1. Leave both untouched.
        if ($existingPage === null) {
            unset($values[$formsKey], $values[$countKey], $values[$firstStampKey]);
            $this->logger->record([
                'form_id'        => '',
                'form_name'      => $formName,
                'submission_id'  => null,
                'action'         => 'aggregate_skipped',
                'notion_page_id' => $matchedPageId,
                'error'          => 'Could not read the matched page; Forms Submitted and Submission Count were left unchanged. ' . ($this->client->getLastError() ?? ''),
                'source'         => 'system',
            ]);
            return $this->applyUpdate($matchedPageId, $values, $schema, $logBlocks);
        }

        // $existingPage is non-null from here: the null case returned above.
        $existingForms = [];
        $existingCount = 0;
        $countReadable = true;
        $multiSel = $existingPage['properties'][$formsKey]['multi_select'] ?? null;
        if (is_array($multiSel)) {
            foreach ($multiSel as $opt) {
                if (is_array($opt) && isset($opt['name'])) {
                    $existingForms[] = (string) $opt['name'];
                }
            }
        }
        // Only trust a count we actually read as a number. If the column was
        // turned into a formula or rollup, `number` is absent — and falling back
        // to 0 would write 1 back, silently resetting a count that had reached
        // 40. Leave the column alone in that case.
        $readCount = $existingPage['properties'][$countKey]['number'] ?? null;
        if (is_numeric($readCount)) {
            $existingCount = (int) $readCount;
        } else {
            $countReadable = false;
        }
        // ⚠ Compare the TRUNCATED name. Notion holds these clipped to 100 chars
        // (multi-select's option limit), so comparing the full name means a
        // long form name never matches what is already there and gets appended
        // again on every single dedup update.
        $shortFormName = mb_substr($formName, 0, 100);
        if ($shortFormName !== '' && !in_array($shortFormName, $existingForms, true)) {
            $existingForms[] = $shortFormName;
        }
        if ($existingForms !== []) {
            $values[$formsKey] = [
                'multi_select' => array_map(static fn(string $n): array => ['name' => $n], $existingForms),
            ];
        }
        if ($countReadable) {
            $values[$countKey] = ['number' => $existingCount + 1];
        } else {
            unset($values[$countKey]);
        }

        // Preserve First Submitted on dedup — never overwrite. The one
        // exception is a stored value that cannot be a first contact at all
        // (see isImplausibleStamp): those are the cast bug written into the
        // database, and because a matched row is only ever UPDATED, preserving
        // one preserves it forever. Repair it, and say so in the log.
        $storedFirst = $existingPage['properties'][$firstStampKey]['date']['start'] ?? null;
        $repairing   = self::isImplausibleStamp(is_string($storedFirst) ? $storedFirst : null);

        if (!$repairing) {
            unset($values[$firstStampKey]);
        }

        // The title carries the same broken stamp — `{form} — 1969-12-31 19:33`
        // — and the title is what the studio reads in every view. Restamp it
        // only when it is still in the shape this plugin generated; a title
        // somebody renamed is theirs, wrong date and all.
        $storedTitle    = self::pageTitleText($existingPage, $schema['titleProperty'] ?? null);
        $repairingTitle = $repairing
            && $storedTitle !== null
            && self::titleCarriesImplausibleStamp($storedTitle);

        if ($repairing) {
            $this->recordDateRepair($matchedPageId, $formName, (string) $storedFirst, $repairingTitle);
        }

        return $this->applyUpdate($matchedPageId, $values, $schema, $logBlocks, $repairingTitle);
    }

    /**
     * @param array<string, array<string,mixed>> $values
     * @param array<string,mixed>                $schema
     * @param list<array<string,mixed>>          $logBlocks
     * @return array{action:string, pageId:string}
     */
    private function applyUpdate(
        string $matchedPageId,
        array $values,
        array $schema,
        array $logBlocks,
        bool $restampTitle = false
    ): array {
        // Don't overwrite the page title — it preserves "first contact". The
        // exception is a title still carrying the epoch stamp the cast bug wrote
        // (decided in tryDedup, where the stored title is in scope).
        $titleProperty = $schema['titleProperty'] ?? null;
        if ($titleProperty !== null && !$restampTitle) {
            unset($values[$titleProperty]);
        }

        $updateOk = true;
        if ($values !== []) {
            $updateOk = $this->client->updatePage($matchedPageId, $values);
        }
        if (!$updateOk) {
            return ['action' => 'failed', 'pageId' => $matchedPageId];
        }

        $bodyOk = true;
        if ($logBlocks !== []) {
            $bodyOk = $this->client->appendBlocks($matchedPageId, $logBlocks);
        }

        return ['action' => 'updated', 'pageId' => $matchedPageId, 'bodyOk' => $bodyOk];
    }

    /**
     * The page was written but its body was not.
     *
     * 🚨 This used to be silent. `appendBlocks`' return was ignored at both call
     * sites, so a body Notion refused — over its 100-block cap, most often —
     * left a page with properties and no transcript, reported as a clean
     * 'created'. The row is worth writing precisely because the sync otherwise
     * succeeded: nothing else in the plugin would ever mention it.
     *
     * @param array<string,mixed> $payload
     */
    private function recordBodyFailure(string $formId, string $formName, string $pageId, array $payload): void
    {
        $this->logger->record([
            'form_id'        => $formId,
            'form_name'      => $formName,
            'submission_id'  => isset($payload['submissionId']) ? (int) $payload['submissionId'] : null,
            'action'         => 'body_skipped',
            'notion_page_id' => $pageId,
            'error'          => 'The page was written but its body was not. ' . ($this->client->getLastError() ?? ''),
            'source'         => (string) ($payload['source'] ?? 'live'),
        ]);
    }

    /**
     * @param list<string> $matchedPageIds
     */
    private function recordConflict(
        string $databaseId,
        string $dedupKey,
        string $dedupValue,
        array $matchedPageIds,
        string $formName
    ): void {
        $message = sprintf(
            'Dedup conflict: %d Notion pages matched %s = %s. Used the first; the rest are diverging silently. Page IDs: %s',
            count($matchedPageIds),
            $dedupKey,
            $dedupValue,
            implode(', ', $matchedPageIds)
        );
        $this->logger->record([
            'form_id'        => '',
            'form_name'      => $formName,
            'submission_id'  => null,
            'action'         => 'dedup_conflict',
            'notion_page_id' => $matchedPageIds[0] ?? '',
            'error'          => $message,
            'source'         => 'system',
        ]);
        DebugLog::warning($message . ' (database ' . $databaseId . ')');
    }

    /**
     * The Notion query filter that finds rows whose `$name` column equals
     * `$value`, or null for a column type that cannot be matched on.
     *
     * Public so the email-change sync (EmailChangeSync) finds a member's row
     * by exactly the rule that matched it here, and the two cannot drift.
     *
     * @return array<string,mixed>|null
     */
    public static function buildDedupFilter(string $name, string $type, string $value): ?array
    {
        return match ($type) {
            'email'        => ['property' => $name, 'email'        => ['equals' => $value]],
            'phone_number' => ['property' => $name, 'phone_number' => ['equals' => $value]],
            'url'          => ['property' => $name, 'url'          => ['equals' => $value]],
            'rich_text'    => ['property' => $name, 'rich_text'    => ['equals' => $value]],
            'title'        => ['property' => $name, 'title'        => ['equals' => $value]],
            'select'       => ['property' => $name, 'select'       => ['equals' => $value]],
            default        => null,
        };
    }

    /**
     * The page body — one bullet per field, under a dated heading.
     *
     * 🚨 $overrides is not decoration. "Skip this field" removed the field from
     * the PROPERTIES and nothing else, so a value someone marked skip because
     * it was sensitive — an internal note, an ID number — was still written
     * verbatim as a bullet on the same Notion page. The setting means don't
     * sync it, and the page body is syncing it.
     *
     * @param array<int, mixed>          $fields
     * @param array<string, mixed>       $overrides Per-field settings for this form.
     * @return list<array<string,mixed>>
     */
    private function buildLogBlocks(string $formName, array $fields, ?string $sourceUrl, int $submittedAt, array $overrides = []): array
    {
        $stamp   = function_exists('wp_date') ? wp_date('Y-m-d H:i T', $submittedAt) : gmdate('Y-m-d H:i \U\T\C', $submittedAt);
        $heading = ($formName !== '' ? $formName : 'Submission') . ' — ' . $stamp;

        $blocks = [
            [
                'object'    => 'block',
                'type'      => 'heading_3',
                'heading_3' => [
                    'rich_text' => [['type' => 'text', 'text' => ['content' => $heading]]],
                ],
            ],
        ];

        if ($sourceUrl !== null) {
            $blocks[] = $this->bulletBlock('Page: ' . $sourceUrl);
        }

        foreach ($fields as $field) {
            $field = (array) $field;
            $type  = (string) ($field['type'] ?? '');
            if (in_array($type, Plugin::EXCLUDED_FIELD_TYPES, true)) {
                continue;
            }
            $fieldId = (string) ($field['id'] ?? '');
            if ($fieldId !== '' && ($overrides[$fieldId]['scope'] ?? null) === Plugin::FIELD_SCOPE_SKIP) {
                continue;
            }
            $label = trim((string) ($field['title'] ?? $field['id'] ?? ''));
            if ($label === '') {
                continue;
            }
            $rawValue = is_string($field['value'] ?? null) ? (string) $field['value'] : '';
            if ($rawValue !== '' && HtmlValueRenderer::looksLikeHtml($rawValue)) {
                $children = HtmlValueRenderer::toNotionBlocks($rawValue);
                if ($children !== []) {
                    $blocks[] = $this->bulletBlockWithChildren($label, $children);
                    continue;
                }
            }
            $value = $this->fieldRawString($field);
            if ($value === '') {
                continue;
            }
            $blocks[] = $this->bulletBlock($label . ': ' . $value);
        }

        return $blocks;
    }

    /**
     * @param list<array<string,mixed>> $children
     * @return array<string,mixed>
     */
    private function bulletBlockWithChildren(string $text, array $children): array
    {
        return [
            'object'             => 'block',
            'type'               => 'bulleted_list_item',
            'bulleted_list_item' => [
                'rich_text' => [['type' => 'text', 'text' => ['content' => mb_substr($text, 0, 2000)]]],
                'children'  => $children,
            ],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function bulletBlock(string $text): array
    {
        return [
            'object'             => 'block',
            'type'               => 'bulleted_list_item',
            'bulleted_list_item' => [
                'rich_text' => [['type' => 'text', 'text' => ['content' => mb_substr($text, 0, 2000)]]],
            ],
        ];
    }
}
