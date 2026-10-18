<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\Core\Async\JobRunner;
use GatherGrove\NotionSync\Integrations\BookingIntegration;
use GatherGrove\NotionSync\Integrations\PulseIntegration;

/**
 * Keeps a member's Notion row when their email changes
 * (core `member-email-change-spec.md` §6).
 *
 * ## 🚨 Why this exists
 *
 * Booking and Pulse find a member's row by its Email column. Change the
 * member's email and the next sync matches nothing, so it CREATES a second
 * row under the new address — and the old row, with all its history, never
 * updates again. So when core says the email changed, this finds the row by
 * the OLD address and rewrites its Email to the new one. It never creates a
 * row.
 *
 * ## What it touches
 *
 * Every database + Email column a person's row can live in ({@see targets()}):
 * Booking's route, Pulse's route, and — when form dedup is on — the default
 * database's dedup column. Each is resolved exactly as the write path resolves
 * it (per-form and per-source database routes, the shared-fields list, the
 * per-form field override, the column rename map), so the lookup cannot miss a
 * row the writer would have found.
 *
 * ## Edge cases (decided — see the PR / CHANGELOG 0.53.0)
 *
 *  - Not connected (no token, no database): nothing is queued.
 *  - No row has the old email: nothing to do; a debug line, nothing in the
 *    studio's activity log. This is also what makes a second event for the
 *    same change a no-op.
 *  - Several rows have the old email: ALL of them move. They are already the
 *    same person by the plugin's own matching rule; leaving any behind would
 *    strand it on an address nobody writes to.
 *  - A row ALREADY has the new email (another person's, or one a sync created
 *    before this ran): nothing moves. Two rows with one email would make every
 *    later sync a dedup conflict, and merging rows silently is the data loss
 *    the plugin refuses everywhere else. Both rows stay, and an
 *    `email_conflict` entry in the activity log names them for the studio to
 *    merge in Notion.
 *
 * ## Never blocks the save
 *
 * The event only queues an Action Scheduler job. The job retries ONCE, ten
 * minutes later, on a failure a retry could fix (rate limit, 5xx, timeout) —
 * Booking's StripeCustomerSync pattern — and records a `failed` entry in the
 * activity log if that fails too. A permanent failure (revoked token, deleted
 * database) is logged at once, without a retry.
 *
 * @since 0.53.0
 */
final class EmailChangeSync
{
    /** Core's event — fired once per change, after the WP user is saved. */
    public const EVENT = 'gather_grove/member/email_changed';

    /** The Action Scheduler hook the work runs on. */
    public const HOOK = 'gather_grove_notion_sync_email_changed';

    public const RETRY_AFTER = 10 * MINUTE_IN_SECONDS;

    private const GROUP  = 'notion-sync';
    private const SOURCE = 'email_change';

    /** What run() did. */
    public const UPDATED         = 'updated';
    public const NO_MATCH        = 'no_match';
    public const CONFLICT        = 'conflict';
    public const NOT_CONNECTED   = 'not_connected';
    public const RETRY_SCHEDULED = 'retry_scheduled';
    public const FAILED          = 'failed';

    /** Column types an email can be matched in and written to. */
    private const EMAIL_TYPES = ['email', 'rich_text'];

    public function __construct(
        private readonly TokenStore $tokenStore,
        private readonly NotionClient $client,
        private readonly SchemaManager $schemaManager,
        private readonly DatabaseRouter $router,
        private readonly ColumnRenamer $columnRenamer,
        private readonly Logger $logger,
    ) {
    }

    public function register(): void
    {
        add_action(self::EVENT, [$this, 'onEmailChanged'], 10, 4);
        add_action(self::HOOK, [$this, 'run'], 10, 5);
    }

    /**
     * Queue the row move. Does no Notion work in the request that saved the
     * user.
     *
     * @param mixed $context unused — who changed it does not change the row.
     */
    public function onEmailChanged(mixed $userId, mixed $old, mixed $new, mixed $context = []): void
    {
        $old = trim((string) $old);
        $new = trim((string) $new);

        if ($old === '' || $new === '' || $old === $new) {
            return;
        }

        if (!$this->isConnected()) {
            return;
        }

        JobRunner::enqueue(self::HOOK, [(int) $userId, $old, $new, 0, []], self::GROUP);
    }

    /**
     * Move every row with the old email to the new one.
     *
     * @param mixed $moved Page ids an earlier attempt already moved, so a retry
     *                     does not read them as "a row already has the new
     *                     email".
     * @return string One of the status constants.
     */
    public function run(mixed $userId, mixed $old, mixed $new, mixed $attempt = 0, mixed $moved = []): string
    {
        $old     = trim((string) $old);
        $new     = trim((string) $new);
        $attempt = (int) $attempt;
        $moved   = is_array($moved) ? array_values(array_map('strval', $moved)) : [];

        if ($old === '' || $new === '' || $old === $new) {
            return self::NO_MATCH;
        }

        if (!$this->isConnected()) {
            return self::NOT_CONNECTED;
        }

        $outcomes = [];
        $failure  = null;

        foreach ($this->targets() as $target) {
            $outcome = $this->moveRows($target['db'], $target['column'], $old, $new, $moved);

            if ($outcome === self::FAILED) {
                $failure = $this->client->getLastError() ?? 'Notion request failed';

                if ($this->client->lastErrorIsPermanent()) {
                    // A revoked token or a deleted database fails every target
                    // and every retry the same way.
                    return $this->recordFailure((int) $userId, $old, $new, $failure);
                }

                continue;
            }

            $outcomes[] = $outcome;
        }

        if ($failure !== null) {
            if ($attempt === 0) {
                JobRunner::schedule(
                    time() + self::RETRY_AFTER,
                    self::HOOK,
                    [(int) $userId, $old, $new, 1, $moved],
                    self::GROUP
                );
                DebugLog::warning('Email change: Notion update failed, retrying in 10 minutes. ' . $failure);
                return self::RETRY_SCHEDULED;
            }

            return $this->recordFailure((int) $userId, $old, $new, $failure);
        }

        if (in_array(self::UPDATED, $outcomes, true)) {
            return self::UPDATED;
        }

        if (in_array(self::CONFLICT, $outcomes, true)) {
            return self::CONFLICT;
        }

        DebugLog::debug('Email change: no Notion row has the old email; nothing to update.', ['user_id' => (int) $userId]);
        return self::NO_MATCH;
    }

    /**
     * Every database + column a person's row can live in, as the write path
     * would resolve them, without duplicates.
     *
     * @return list<array{db:string, column:string}>
     */
    public function targets(): array
    {
        $targets = [];

        $add = static function (string $db, string $column) use (&$targets): void {
            if ($db === '' || $column === '') {
                return;
            }
            $targets[$db . "\0" . $column] = ['db' => $db, 'column' => $column];
        };

        // Booking: the email field goes through PropertyMapper like any form
        // field, so the column is `Email` when Email is a shared field and
        // `Gather Grove Booking: Email` otherwise — and the per-form field
        // override can rename or skip it.
        $bookingDb = $this->router->resolve(BookingIntegration::FORM_ID, BookingIntegration::FORM_ID);
        $overrides = get_option(Plugin::OPTION_FORM_FIELD_OVERRIDES, []);
        $override  = is_array($overrides) && is_array($overrides[BookingIntegration::FORM_ID]['email'] ?? null)
            ? $overrides[BookingIntegration::FORM_ID]['email']
            : null;
        $mapped = PropertyMapper::map(
            ['id' => 'email', 'title' => 'Email', 'type' => 'email', 'multiple' => false, 'value' => ''],
            BookingIntegration::FORM_NAME,
            Plugin::sharedFields(),
            $override
        );
        if ($mapped !== null) {
            $add($bookingDb, $this->columnRenamer->applyToName($mapped['name'], $bookingDb));
        }

        // Pulse: an upsert writes the bare column it names, `Email`.
        $pulseDb = $this->router->resolve(PulseIntegration::FORM_ID, 'pulse');
        $add($pulseDb, $this->columnRenamer->applyToName('Email', $pulseDb));

        // Form submissions merge into a person's row only with dedup on.
        if ((bool) get_option(Plugin::OPTION_DEDUP_ENABLED, false)) {
            $key = trim((string) get_option(Plugin::OPTION_DEDUP_KEY, Plugin::DEFAULT_DEDUP_KEY));
            $db  = $this->router->defaultDatabaseId();
            if ($key !== '') {
                $add($db, $this->columnRenamer->applyToName($key, $db));
            }
        }

        return array_values($targets);
    }

    /**
     * @param list<string> $moved Updated in place with the pages this call moves.
     * @return string UPDATED | NO_MATCH | CONFLICT | FAILED
     */
    private function moveRows(string $databaseId, string $column, string $old, string $new, array &$moved): string
    {
        $schema = $this->schemaManager->getSchema($databaseId);
        if ($schema === null) {
            return self::FAILED;
        }

        $type = $schema['properties'][$column] ?? null;
        if ($type === null || !in_array($type, self::EMAIL_TYPES, true)) {
            // No such column (or one an email cannot live in): no row can
            // carry the old address there.
            return self::NO_MATCH;
        }

        $oldFilter = SubmissionSyncer::buildDedupFilter($column, $type, $old);
        $newFilter = SubmissionSyncer::buildDedupFilter($column, $type, $new);
        $value     = PropertyMapper::coerceValue($new, $type);
        if ($oldFilter === null || $newFilter === null || $value === null) {
            return self::NO_MATCH;
        }

        $oldRows = $this->client->queryDatabase($databaseId, $oldFilter, 100);
        if ($oldRows === null) {
            return self::FAILED;
        }
        if ($oldRows === []) {
            return self::NO_MATCH;
        }

        $newRows = $this->client->queryDatabase($databaseId, $newFilter, 100);
        if ($newRows === null) {
            return self::FAILED;
        }

        // A change of case alone can match the same rows both ways; those, and
        // rows an earlier attempt moved, are not someone else's row.
        $taken = array_values(array_diff($newRows, $oldRows, $moved));
        if ($taken !== []) {
            $this->recordConflict($databaseId, $column, $old, $new, $oldRows, $taken);
            return self::CONFLICT;
        }

        foreach ($oldRows as $pageId) {
            if (!$this->client->updatePage($pageId, [$column => $value])) {
                return self::FAILED;
            }
            $moved[] = $pageId;
        }

        $this->logger->record([
            'form_id'        => '',
            'form_name'      => '',
            'submission_id'  => null,
            'action'         => 'email_changed',
            'notion_page_id' => $oldRows[0],
            'error'          => sprintf(
                /* translators: 1: number of Notion rows, 2: column name, 3: old email, 4: new email */
                _n(
                    'Moved %1$d row\'s %2$s from %3$s to %4$s after the member changed their email.',
                    'Moved %1$d rows\' %2$s from %3$s to %4$s after the member changed their email.',
                    count($oldRows),
                    'gather-grove-notion-sync'
                ),
                count($oldRows),
                $column,
                $old,
                $new
            ),
            'source'         => self::SOURCE,
        ]);

        return self::UPDATED;
    }

    /**
     * @param list<string> $oldRows
     * @param list<string> $taken
     */
    private function recordConflict(string $databaseId, string $column, string $old, string $new, array $oldRows, array $taken): void
    {
        $message = sprintf(
            /* translators: 1: new email, 2: column name, 3: old email, 4: page ids with the old email, 5: page ids with the new email */
            __('A member changed their email to %1$s, but a row already has that %2$s. Both rows were left as they are so nothing is merged by mistake; merge them in Notion. Rows with %3$s: %4$s. Rows with %1$s: %5$s.', 'gather-grove-notion-sync'),
            $new,
            $column,
            $old,
            implode(', ', $oldRows),
            implode(', ', $taken)
        );

        $this->logger->record([
            'form_id'        => '',
            'form_name'      => '',
            'submission_id'  => null,
            'action'         => 'email_conflict',
            'notion_page_id' => $oldRows[0] ?? '',
            'error'          => $message,
            'source'         => self::SOURCE,
        ]);
        DebugLog::warning($message . ' (database ' . $databaseId . ')');
    }

    private function recordFailure(int $userId, string $old, string $new, string $error): string
    {
        $this->logger->record([
            'form_id'        => '',
            'form_name'      => '',
            'submission_id'  => null,
            'action'         => 'failed',
            'notion_page_id' => '',
            'error'          => sprintf(
                /* translators: 1: old email, 2: new email, 3: the Notion error */
                __('Could not move the Notion row from %1$s to %2$s after an email change: %3$s The next sync may add a second row; change the Email in Notion by hand.', 'gather-grove-notion-sync'),
                $old,
                $new,
                $error
            ),
            'source'         => self::SOURCE,
        ]);
        DebugLog::error('Email change: Notion update failed for user ' . $userId . ': ' . $error);

        return self::FAILED;
    }

    private function isConnected(): bool
    {
        return $this->tokenStore->get() !== '' && $this->targets() !== [];
    }
}
