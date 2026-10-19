<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A member's personal data in Sync for Notion: export it, erase it, and
 * archive the rows this site put in the studio's Notion workspace
 * (core member-lifecycle spec §3.4, phase A6; audit ID-5, ID-14).
 *
 * ## What the plugin holds about a person
 *
 * There is no person table. A person shows up in three local places, and in
 * the studio's Notion databases:
 *
 *  - the activity log (`wp_gg_notion_sync_log`): the email-change and
 *    conflict entries name the address;
 *  - queued work: a submission waiting for a retry, or an email-change move,
 *    carries the whole payload in Action Scheduler's args;
 *  - core's dead-letter log: the same payloads, for retries that gave up;
 *  - Notion: the rows themselves. They are found the way the write path
 *    finds a person's row — by the Email column of every database a person's
 *    row can live in ({@see targets()}). There is no local page↔person map.
 *
 * ## Erase
 *
 * Everything local is DELETED (nothing here is a record the books need).
 * Queued work is cancelled first: a retry that ran after the erase would put
 * the row straight back into Notion. In Notion the rows are ARCHIVED
 * (`"archived": true`, the API cannot hard-delete); the studio can empty them
 * from Notion's trash.
 *
 * ## Hooks
 *
 * Core 0.88.0's runner ({@see \GatherGrove\Core\Identity\MemberPrivacy}) by
 * name only: `gather_grove/member/export`, `…/erase` (local rows), and
 * `…/erased` (Notion, once, after the last page). Under an older vendored core
 * those never fire, so this registers its own WordPress exporter and eraser —
 * only while core's class is absent, so nothing is exported twice.
 *
 * Notion is searched by `confirmed_emails` only — the address WordPress made
 * the person confirm — never by every past address in `emails`: a past
 * address may have been a typo, and its rows a stranger's. Local rows match
 * every address in `emails`.
 *
 * Never throws. A Notion failure is logged (activity log + debug log), never
 * blocks the erase, and reaches the request screen through core's
 * `MemberPrivacy::note()` (or, without it, an up-front line at erase time).
 *
 * @since 0.55.0
 */
final class MemberPrivacy
{
    public const FILTER_EXPORT = 'gather_grove/member/export';
    public const FILTER_ERASE  = 'gather_grove/member/erase';
    public const EVENT_ERASED  = 'gather_grove/member/erased';

    /** Core's runner; while it is loaded, the fallback exporter stays out. */
    public const CORE_CLASS = 'GatherGrove\\Core\\Identity\\MemberPrivacy';

    public const KEY = 'gather-grove-notion-sync';

    private const SOURCE = 'privacy';

    /** Query → archive rounds per database + address (100 rows each). */
    private const MAX_ROUNDS = 20;

    /** Column types an email can be matched in. */
    private const EMAIL_TYPES = ['email', 'rich_text'];

    /**
     * Test seam: where `member/erased` lines go instead of core's note().
     *
     * @var callable|null
     */
    private static $noteSink = null;

    public function __construct(
        private readonly TokenStore $tokenStore,
        private readonly NotionClient $client,
        private readonly SchemaManager $schemaManager,
        private readonly DatabaseRouter $router,
        private readonly ColumnRenamer $columnRenamer,
        private readonly EmailChangeSync $emailChangeSync,
        private readonly Logger $logger,
    ) {
    }

    public function register(): void
    {
        add_filter(self::FILTER_EXPORT, [$this, 'onExport'], 10, 3);
        add_filter(self::FILTER_ERASE, [$this, 'onErase'], 10, 3);
        add_action(self::EVENT_ERASED, [$this, 'onErased'], 10, 2);

        add_filter('wp_privacy_personal_data_exporters', [$this, 'registerExporter'], 10, 1);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'registerEraser'], 10, 1);
    }

    // ------------------------------------------------------------------
    // Core's runner.
    // ------------------------------------------------------------------

    /**
     * @param mixed $result {data, done}
     * @param mixed $who    user_id, emails, email
     * @param mixed $page   1-based
     * @return array<string, mixed>
     */
    public function onExport(mixed $result, mixed $who = [], mixed $page = 1): array
    {
        $result = is_array($result) ? $result : ['data' => [], 'done' => true];
        $result['data'] = is_array($result['data'] ?? null) ? $result['data'] : [];

        // Everything fits in one page; later pages belong to other plugins.
        if ((int) $page > 1) {
            return $result;
        }

        try {
            foreach ($this->exportItems(self::normalizeWho($who)) as $item) {
                $result['data'][] = $item;
            }
        } catch (\Throwable $e) {
            DebugLog::error('Privacy export failed: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * @param mixed $result  {items_removed, items_retained, messages, done}
     * @param mixed $who     user_id, emails, email
     * @param mixed $context page, source
     * @return array<string, mixed>
     */
    public function onErase(mixed $result, mixed $who = [], mixed $context = []): array
    {
        $result = is_array($result) ? $result : [];
        $who    = self::normalizeWho($who);

        try {
            $removed = $this->eraseLocal($who);
            // With core's note(), the real outcome is reported from
            // `member/erased`; without it, say up front what will happen.
            $messages = self::noteSink() === null ? $this->notionNotice($who, false) : [];
        } catch (\Throwable $e) {
            DebugLog::error('Privacy erase failed: ' . $e->getMessage());
            $removed  = 0;
            $messages = [];
        }

        return self::mergeErase($result, $removed, 0, $messages);
    }

    /**
     * Archive the person's rows in Notion, once, after the last page.
     *
     * @param mixed $who
     * @param mixed $context unused
     */
    public function onErased(mixed $who = [], mixed $context = []): void
    {
        $messages = [];
        try {
            $this->archiveInNotion(self::normalizeWho($who), $messages);
        } catch (\Throwable $e) {
            DebugLog::error('Privacy erase: archiving in Notion failed: ' . $e->getMessage());
        }

        $sink = self::noteSink();
        if ($sink !== null) {
            foreach ((array) $messages as $message) {
                $sink((string) $message);
            }
        }
    }

    /**
     * Swap where `member/erased` lines go (tests); null restores core's note().
     */
    public static function useNoteSink(?callable $sink): void
    {
        self::$noteSink = $sink;
    }

    /**
     * Core's `MemberPrivacy::note()` when loaded (core ≥ 0.88.0), else null.
     */
    private static function noteSink(): ?callable
    {
        if (self::$noteSink !== null) {
            return self::$noteSink;
        }
        if (class_exists(self::CORE_CLASS) && method_exists(self::CORE_CLASS, 'note')) {
            return [self::CORE_CLASS, 'note'];
        }
        return null;
    }

    // ------------------------------------------------------------------
    // WordPress's own tools, while core's runner is absent.
    // ------------------------------------------------------------------

    /**
     * @param mixed $exporters
     * @return array<string, mixed>
     */
    public function registerExporter(mixed $exporters): array
    {
        $exporters = is_array($exporters) ? $exporters : [];
        if (!class_exists(self::CORE_CLASS)) {
            $exporters[self::KEY] = [
                'exporter_friendly_name' => __('Sync for Notion', 'gather-grove-notion-sync'),
                'callback'               => [$this, 'wpExport'],
            ];
        }
        return $exporters;
    }

    /**
     * @param mixed $erasers
     * @return array<string, mixed>
     */
    public function registerEraser(mixed $erasers): array
    {
        $erasers = is_array($erasers) ? $erasers : [];
        if (!class_exists(self::CORE_CLASS)) {
            $erasers[self::KEY] = [
                'eraser_friendly_name' => __('Sync for Notion', 'gather-grove-notion-sync'),
                'callback'             => [$this, 'wpErase'],
            ];
        }
        return $erasers;
    }

    /**
     * @param mixed $email
     * @param mixed $page
     * @return array{data: list<array<string, mixed>>, done: bool}
     */
    public function wpExport(mixed $email, mixed $page = 1): array
    {
        $result = $this->onExport(['data' => [], 'done' => true], self::whoFor((string) $email), $page);

        return ['data' => array_values($result['data']), 'done' => true];
    }

    /**
     * One page: local rows, then Notion, so a Notion failure reaches the
     * request screen.
     *
     * @param mixed $email
     * @param mixed $page
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
     */
    public function wpErase(mixed $email, mixed $page = 1): array
    {
        $who = self::whoFor((string) $email);

        try {
            $removed  = $this->eraseLocal($who);
            $removed += $this->archiveInNotion($who, $messages);
        } catch (\Throwable $e) {
            DebugLog::error('Privacy erase failed: ' . $e->getMessage());
            $removed  = 0;
            $messages = [];
        }

        $result = self::mergeErase([], $removed, 0, $messages ?? []);

        return [
            'items_removed'  => (bool) $result['items_removed'],
            'items_retained' => false,
            'messages'       => array_values($result['messages']),
            'done'           => true,
        ];
    }

    // ------------------------------------------------------------------
    // Export.
    // ------------------------------------------------------------------

    /**
     * @param array{user_id:int, emails:list<string>, email:string, confirmed:list<string>} $who
     * @return list<array<string, mixed>>
     */
    public function exportItems(array $who): array
    {
        $items = [];

        foreach ($this->logRows($who['emails']) as $row) {
            $items[] = [
                'group_id'    => 'gather-grove-notion-sync-activity',
                'group_label' => __('Sync for Notion activity', 'gather-grove-notion-sync'),
                'item_id'     => 'gather-grove-notion-sync-log-' . (int) $row['id'],
                'data'        => self::pairs([
                    __('Date', 'gather-grove-notion-sync')        => (string) $row['created_at'],
                    __('What happened', 'gather-grove-notion-sync') => (string) $row['action'],
                    __('Form', 'gather-grove-notion-sync')        => (string) $row['form_name'],
                    __('Notion page', 'gather-grove-notion-sync') => (string) $row['notion_page_id'],
                    __('Details', 'gather-grove-notion-sync')     => (string) $row['error'],
                ]),
            ];
        }

        foreach ($this->queuedJobs($who) as $id => $job) {
            $items[] = [
                'group_id'    => 'gather-grove-notion-sync-queue',
                'group_label' => __('Waiting to be sent to Notion', 'gather-grove-notion-sync'),
                'item_id'     => 'gather-grove-notion-sync-job-' . $id,
                'data'        => self::pairs([
                    __('Form', 'gather-grove-notion-sync')       => self::formNameOf($job['args']),
                    __('Due', 'gather-grove-notion-sync')        => $job['due'],
                    __('Fields', 'gather-grove-notion-sync')     => self::fieldsOf($job['args']),
                ]),
            ];
        }

        foreach ($this->deadLetters($who['emails']) as $row) {
            $args    = json_decode((string) $row['args'], true);
            $args    = is_array($args) ? $args : [];
            $items[] = [
                'group_id'    => 'gather-grove-notion-sync-failed',
                'group_label' => __('Not sent to Notion', 'gather-grove-notion-sync'),
                'item_id'     => 'gather-grove-notion-sync-dead-' . (int) $row['id'],
                'data'        => self::pairs([
                    __('Date', 'gather-grove-notion-sync')    => (string) $row['created_at'],
                    __('Form', 'gather-grove-notion-sync')    => self::formNameOf($args),
                    __('Fields', 'gather-grove-notion-sync')  => self::fieldsOf($args),
                    __('Details', 'gather-grove-notion-sync') => (string) $row['last_error'],
                ]),
            ];
        }

        if ($this->hasDestination()) {
            $items[] = [
                'group_id'    => 'gather-grove-notion-sync-notion',
                'group_label' => __('Copies in Notion', 'gather-grove-notion-sync'),
                'item_id'     => 'gather-grove-notion-sync-notion',
                'data'        => [[
                    'name'  => __('Where', 'gather-grove-notion-sync'),
                    'value' => __('This site sends form entries, bookings and member details to the studio\'s own Notion workspace. Those rows are kept there, not on this site; ask the studio for a copy of them.', 'gather-grove-notion-sync'),
                ]],
            ];
        }

        return $items;
    }

    // ------------------------------------------------------------------
    // Erase.
    // ------------------------------------------------------------------

    /**
     * Delete every local row about the person. Idempotent.
     *
     * @param array{user_id:int, emails:list<string>, email:string, confirmed:list<string>} $who
     * @return int Rows and jobs removed.
     */
    public function eraseLocal(array $who): int
    {
        global $wpdb;
        $removed = 0;

        // Queued work first: a retry that ran after the erase would put the
        // row straight back into Notion.
        foreach (array_keys($this->queuedJobs($who)) as $actionId) {
            try {
                \ActionScheduler::store()->cancel_action($actionId);
                ++$removed;
            } catch (\Throwable $e) {
                DebugLog::warning('Privacy erase: could not cancel queued job ' . $actionId . ': ' . $e->getMessage());
            }
        }

        $logIds = array_map(static fn (array $row): int => (int) $row['id'], $this->logRows($who['emails']));
        if ($logIds !== []) {
            $removed += (int) $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE FIND_IN_SET(id, %s)',
                $wpdb->prefix . Logger::TABLE,
                implode(',', $logIds)
            ));
        }

        $deadIds = array_map(static fn (array $row): int => (int) $row['id'], $this->deadLetters($who['emails']));
        if ($deadIds !== []) {
            $removed += (int) $wpdb->query($wpdb->prepare(
                'DELETE FROM %i WHERE FIND_IN_SET(id, %s)',
                self::deadLetterTable(),
                implode(',', $deadIds)
            ));
        }

        return $removed;
    }

    /**
     * Archive every Notion row with one of the person's addresses in an Email
     * column a person's row lives in. Idempotent: an archived page no longer
     * matches a database query.
     *
     * @param array{user_id:int, emails:list<string>, email:string, confirmed:list<string>} $who
     * @param list<string>|null $messages Filled with what the request screen should say.
     * @return int Pages archived.
     */
    public function archiveInNotion(array $who, ?array &$messages = null): int
    {
        $messages = [];

        if ($who['confirmed'] === []) {
            return 0;
        }

        if (!$this->isConnected()) {
            $messages = $this->notionNotice($who, true);
            return 0;
        }

        $archived = 0;
        $failure  = null;

        foreach ($this->targets() as $target) {
            foreach ($who['confirmed'] as $address) {
                $outcome = $this->archiveRows($target['db'], $target['column'], $address);
                if ($outcome === null) {
                    $failure ??= $this->client->getLastError() ?? 'Notion request failed';
                    continue;
                }
                $archived += $outcome;
            }
        }

        if ($archived > 0) {
            $this->logger->record([
                'action' => 'privacy_erased',
                'error'  => sprintf(
                    /* translators: %d: number of Notion rows */
                    _n(
                        'Archived %d Notion row for a personal-data erasure request.',
                        'Archived %d Notion rows for a personal-data erasure request.',
                        $archived,
                        'gather-grove-notion-sync'
                    ),
                    $archived
                ),
                'source' => self::SOURCE,
            ]);
            $messages[] = sprintf(
                /* translators: %d: number of Notion rows */
                _n(
                    'Sync for Notion archived %d row in your Notion workspace. Empty Notion\'s trash to remove it for good.',
                    'Sync for Notion archived %d rows in your Notion workspace. Empty Notion\'s trash to remove them for good.',
                    $archived,
                    'gather-grove-notion-sync'
                ),
                $archived
            );
        }

        if ($failure !== null) {
            // The address stays out of the log: the request itself names it.
            $this->logger->record([
                'action' => 'failed',
                'error'  => sprintf(
                    /* translators: %s: the Notion error */
                    __('Couldn\'t archive the Notion rows for a personal-data erasure request: %s Search Notion for the address on that request (Tools → Erase Personal Data) and archive the rows by hand.', 'gather-grove-notion-sync'),
                    $failure
                ),
                'source' => self::SOURCE,
            ]);
            DebugLog::error('Privacy erase: Notion archive failed: ' . $failure);
            $messages[] = sprintf(
                /* translators: 1: the Notion error, 2: email address(es) */
                __('Couldn\'t remove from Notion: %1$s; search Notion for %2$s and archive those rows by hand.', 'gather-grove-notion-sync'),
                $failure,
                implode(', ', $who['confirmed'])
            );
        }

        return $archived;
    }

    /**
     * @return int|null Pages archived, or null on a Notion failure.
     */
    private function archiveRows(string $databaseId, string $column, string $address): ?int
    {
        $schema = $this->schemaManager->getSchema($databaseId);
        if ($schema === null) {
            return null;
        }

        $type = $schema['properties'][$column] ?? null;
        if ($type === null || !in_array($type, self::EMAIL_TYPES, true)) {
            return 0;
        }

        $filter = SubmissionSyncer::buildDedupFilter($column, $type, $address);
        if ($filter === null) {
            return 0;
        }

        $archived = 0;
        $seen     = [];
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $rows = $this->client->queryDatabase($databaseId, $filter, 100);
            if ($rows === null) {
                return null;
            }
            // Notion's query is eventually consistent: a page archived a
            // moment ago can still come back once. Never loop on it.
            $rows = array_values(array_diff($rows, $seen));
            if ($rows === []) {
                break;
            }
            foreach ($rows as $pageId) {
                $seen[] = $pageId;
                if ($this->client->archivePage($pageId)) {
                    ++$archived;
                    continue;
                }
                // Already gone (deleted in Notion since the query): nothing
                // left to erase there.
                if ($this->client->lastStatus() !== 404) {
                    return null;
                }
            }
        }

        return $archived;
    }

    /**
     * Every database + Email column a person's row can live in: the email
     * change's targets (Booking, Pulse, the dedup column) plus the shared
     * `Email` column of every database the site writes to, which is where a
     * form entry's address lands when dedup is off.
     *
     * @return list<array{db:string, column:string}>
     */
    public function targets(): array
    {
        $targets = [];
        foreach ($this->emailChangeSync->targets() as $target) {
            $targets[$target['db'] . "\0" . $target['column']] = $target;
        }

        $mapped = PropertyMapper::map(
            ['id' => 'email', 'title' => 'Email', 'type' => 'email', 'multiple' => false, 'value' => ''],
            '',
            Plugin::sharedFields()
        );
        if ($mapped !== null && $mapped['name'] === 'Email') {
            foreach ($this->router->databasesInUse() as $db) {
                $column = $this->columnRenamer->applyToName('Email', $db);
                $targets[$db . "\0" . $column] = ['db' => $db, 'column' => $column];
            }
        }

        return array_values($targets);
    }

    /**
     * @param array{user_id:int, emails:list<string>, email:string, confirmed:list<string>} $who
     * @param bool $afterwards True once the erase has run (the fallback path).
     * @return list<string>
     */
    private function notionNotice(array $who, bool $afterwards): array
    {
        if ($who['confirmed'] === [] || !$this->hasDestination()) {
            return [];
        }

        if (!$this->isConnected()) {
            return [sprintf(
                /* translators: %s: email address(es) */
                __('Rows in your Notion workspace can\'t be found automatically; search Notion for %s.', 'gather-grove-notion-sync'),
                implode(', ', $who['confirmed'])
            )];
        }

        if ($afterwards) {
            return [];
        }

        return [__('Sync for Notion archives this person\'s rows in your Notion workspace (matched by email) when the erase finishes. Any it can\'t reach are listed under Sync for Notion → Activity.', 'gather-grove-notion-sync')];
    }

    // ------------------------------------------------------------------
    // Lookups.
    // ------------------------------------------------------------------

    /**
     * Activity-log rows naming one of the addresses.
     *
     * @param list<string> $emails
     * @return list<array<string, mixed>>
     */
    private function logRows(array $emails): array
    {
        if ($emails === [] || !Logger::tableExists()) {
            return [];
        }

        global $wpdb;
        $out = [];
        foreach ($emails as $address) {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT id, created_at, form_name, action, notion_page_id, error FROM %i WHERE error LIKE %s ORDER BY id ASC',
                $wpdb->prefix . Logger::TABLE,
                '%' . $wpdb->esc_like($address) . '%'
            ), ARRAY_A);
            foreach ((array) $rows as $row) {
                $out[(int) $row['id']] = $row;
            }
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * Core dead-letter rows for this plugin's hooks naming one of the addresses.
     *
     * @param list<string> $emails
     * @return list<array<string, mixed>>
     */
    private function deadLetters(array $emails): array
    {
        $table = self::deadLetterTable();
        if ($emails === [] || $table === '') {
            return [];
        }

        global $wpdb;
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return [];
        }

        $hooks = implode(',', self::hooks());
        $out   = [];
        foreach ($emails as $address) {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT id, created_at, args, last_error FROM %i WHERE FIND_IN_SET(hook, %s) AND LOWER(args) LIKE %s ORDER BY id ASC',
                $table,
                $hooks,
                '%' . $wpdb->esc_like($address) . '%'
            ), ARRAY_A);
            foreach ((array) $rows as $row) {
                $out[(int) $row['id']] = $row;
            }
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * Pending Action Scheduler jobs on this plugin's hooks that carry one of
     * the addresses (or, for an email-change move, the account).
     *
     * @param array{user_id:int, emails:list<string>, email:string, confirmed:list<string>} $who
     * @return array<int, array{args: array<int|string, mixed>, due: string}> action id => job
     */
    private function queuedJobs(array $who): array
    {
        if (!function_exists('as_get_scheduled_actions') || !class_exists('ActionScheduler')) {
            return [];
        }
        if ($who['emails'] === [] && $who['user_id'] <= 0) {
            return [];
        }

        $out = [];
        foreach (self::hooks() as $hook) {
            $actions = as_get_scheduled_actions([
                'hook'     => $hook,
                'status'   => \ActionScheduler_Store::STATUS_PENDING,
                'per_page' => -1,
            ]);
            foreach ((array) $actions as $id => $action) {
                if (!is_object($action) || !method_exists($action, 'get_args')) {
                    continue;
                }
                $args = self::unwrap((array) $action->get_args());
                if (!self::argsAreAbout($hook, $args, $who)) {
                    continue;
                }
                $date = method_exists($action, 'get_schedule') ? $action->get_schedule()->get_date() : null;
                $out[(int) $id] = [
                    'args' => $args,
                    'due'  => $date instanceof \DateTimeInterface ? $date->format('Y-m-d H:i:s') : '',
                ];
            }
        }

        return $out;
    }

    /**
     * @param array<int|string, mixed> $args
     * @param array{user_id:int, emails:list<string>, email:string, confirmed:list<string>} $who
     */
    private static function argsAreAbout(string $hook, array $args, array $who): bool
    {
        if ($hook === EmailChangeSync::HOOK && $who['user_id'] > 0 && (int) ($args[0] ?? 0) === $who['user_id']) {
            return true;
        }

        $haystack = strtolower((string) wp_json_encode($args));
        foreach ($who['emails'] as $address) {
            if ($address !== '' && str_contains($haystack, $address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * JobRunner wraps a registered hook's args in an envelope.
     *
     * @param array<int|string, mixed> $args
     * @return array<int|string, mixed>
     */
    private static function unwrap(array $args): array
    {
        $first = $args[0] ?? null;
        if (count($args) === 1 && is_array($first) && !empty($first['__gg_job']) && is_array($first['args'] ?? null)) {
            return $first['args'];
        }
        return $args;
    }

    /** @return list<string> */
    private static function hooks(): array
    {
        return [
            Plugin::RETRY_HOOK,
            Plugin::LEGACY_RETRY_HOOK,
            Plugin::pre052Name(Plugin::RETRY_HOOK),
            EmailChangeSync::HOOK,
        ];
    }

    private static function deadLetterTable(): string
    {
        if (!class_exists('GatherGrove\\Core\\Async\\DeadLetterLog')) {
            return '';
        }
        return \GatherGrove\Core\Async\DeadLetterLog::table();
    }

    private function hasDestination(): bool
    {
        return $this->router->databasesInUse() !== [];
    }

    private function isConnected(): bool
    {
        return $this->tokenStore->get() !== '' && !$this->tokenStore->isUnreadable() && $this->targets() !== [];
    }

    // ------------------------------------------------------------------
    // Shapes.
    // ------------------------------------------------------------------

    /**
     * @param mixed $who
     * @return array{user_id:int, emails:list<string>, email:string, confirmed:list<string>}
     */
    public static function normalizeWho(mixed $who): array
    {
        $who    = is_array($who) ? $who : [];
        $emails = [];
        foreach ((array) ($who['emails'] ?? []) as $address) {
            $address = strtolower(trim((string) $address));
            if ($address !== '' && is_email($address)) {
                $emails[] = $address;
            }
        }
        $email = strtolower(trim((string) ($who['email'] ?? '')));
        if ($email !== '' && is_email($email)) {
            $emails[] = $email;
        }

        // Outside services: only what WordPress made the person confirm.
        $confirmed = [];
        foreach ((array) ($who['confirmed_emails'] ?? [$email]) as $address) {
            $address = strtolower(trim((string) $address));
            if ($address !== '' && is_email($address)) {
                $confirmed[] = $address;
            }
        }

        return [
            'user_id'   => max(0, (int) ($who['user_id'] ?? 0)),
            'emails'    => array_values(array_unique($emails)),
            'email'     => $email,
            'confirmed' => array_values(array_unique($confirmed)),
        ];
    }

    /**
     * The person for WordPress's own tools (no core runner): the account whose
     * CURRENT address this is, and every address it has had.
     *
     * @return array{user_id:int, emails:list<string>, email:string, confirmed:list<string>}
     */
    public static function whoFor(string $email): array
    {
        $email   = strtolower(trim($email));
        $user    = $email !== '' ? get_user_by('email', $email) : false;
        $userId  = $user ? (int) $user->ID : 0;
        $emails  = $email !== '' ? [$email] : [];

        if ($userId > 0 && class_exists('GatherGrove\\Core\\Identity\\EmailChangeLog')) {
            foreach ((array) \GatherGrove\Core\Identity\EmailChangeLog::for_user($userId, 200) as $row) {
                foreach (['old_email', 'new_email'] as $col) {
                    $emails[] = (string) (is_array($row) ? ($row[$col] ?? '') : '');
                }
            }
        }

        return self::normalizeWho(['user_id' => $userId, 'emails' => $emails, 'email' => $email, 'confirmed_emails' => [$email]]);
    }

    /**
     * Core's `MemberPrivacy::merge_erase()`, inline: older vendored cores lack it.
     *
     * @param array<string, mixed> $result
     * @param list<string>         $messages
     * @return array<string, mixed>
     */
    public static function mergeErase(array $result, int $removed, int $retained, array $messages = [], bool $done = true): array
    {
        if (class_exists(self::CORE_CLASS) && method_exists(self::CORE_CLASS, 'merge_erase')) {
            return \GatherGrove\Core\Identity\MemberPrivacy::merge_erase($result, $removed, $retained, $messages, $done);
        }

        $result['items_removed']  = !empty($result['items_removed']) || $removed > 0;
        $result['items_retained'] = !empty($result['items_retained']) || $retained > 0;
        $result['messages']       = array_merge((array) ($result['messages'] ?? []), $messages);
        $result['done']           = ($result['done'] ?? true) !== false && $done;

        return $result;
    }

    /**
     * @param array<string, string> $map
     * @return list<array{name:string, value:string}>
     */
    private static function pairs(array $map): array
    {
        $out = [];
        foreach ($map as $name => $value) {
            if ($value !== '') {
                $out[] = ['name' => (string) $name, 'value' => $value];
            }
        }
        return $out;
    }

    /** @param array<int|string, mixed> $args A retry job's [databaseId, payload]. */
    private static function formNameOf(array $args): string
    {
        $payload = is_array($args[1] ?? null) ? $args[1] : [];
        return (string) ($payload['formName'] ?? $payload['formId'] ?? '');
    }

    /** @param array<int|string, mixed> $args */
    private static function fieldsOf(array $args): string
    {
        $payload = is_array($args[1] ?? null) ? $args[1] : null;
        if ($payload === null) {
            // An email-change move: [user id, old, new, …].
            return trim((string) ($args[1] ?? '') . ' → ' . (string) ($args[2] ?? ''), ' →');
        }

        $parts = [];
        foreach ((array) ($payload['fields'] ?? []) as $field) {
            if (!is_array($field)) {
                continue;
            }
            $label = (string) ($field['title'] ?? $field['id'] ?? '');
            $value = $field['value'] ?? '';
            $value = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
            if ($label !== '' && $value !== '') {
                $parts[] = $label . ': ' . $value;
            }
        }
        return implode('; ', $parts);
    }
}
