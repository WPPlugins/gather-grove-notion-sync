<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

final class NotionClient
{
    private const ENDPOINT_PAGES     = 'https://api.notion.com/v1/pages';
    private const ENDPOINT_DATABASES = 'https://api.notion.com/v1/databases/';
    private const ENDPOINT_DB_CREATE = 'https://api.notion.com/v1/databases';
    private const ENDPOINT_BLOCKS    = 'https://api.notion.com/v1/blocks/';
    private const ENDPOINT_SEARCH    = 'https://api.notion.com/v1/search';
    private const NOTION_VERSION     = '2022-06-28';
    private const MAX_RETRIES        = 1;
    private const MAX_IN_PROCESS_DELAY = 1;

    /** Notion's hard cap on `children` in one block-append request. */
    private const MAX_BLOCKS_PER_REQUEST = 100;

    private ?string $lastError = null;

    /**
     * Whether {@see $lastError} describes a condition that cannot succeed on a
     * retry — no token, no database id, a rejected request. Retrying those
     * burns the whole backoff ladder and dead-letters the job for nothing.
     */
    private bool $lastErrorPermanent = false;

    /**
     * HTTP status of the last failure, or 0 when the failure was not an HTTP
     * one (no token, no database id, an unreachable host). Exposed so a caller
     * can tell a 400 — the payload disagreed with the database's schema — from
     * a 401, which no amount of refetching the schema will fix.
     */
    private int $lastStatus = 0;

    public function __construct(private readonly TokenStore $tokenStore)
    {
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * True when the last failure was a configuration or request problem rather
     * than a transient one. Callers use this to decide whether a retry is worth
     * scheduling; see SubmissionSyncer::doSync().
     */
    public function lastErrorIsPermanent(): bool
    {
        return $this->lastErrorPermanent;
    }

    /** HTTP status of the last failure, or 0 if it was not an HTTP failure. */
    public function lastStatus(): int
    {
        return $this->lastStatus;
    }

    public function clearLastError(): void
    {
        $this->lastError = null;
        $this->lastErrorPermanent = false;
        $this->lastStatus = 0;
    }

    /**
     * Is an HTTP status one that a retry cannot fix?
     *
     * Permanent: the request was understood and refused — malformed payload
     * (400), revoked or wrong token (401), no access to the resource (403),
     * database or page gone (404). Waiting changes none of those.
     *
     * Transient (and so NOT listed): 409 conflict, 429 rate limit, and every
     * 5xx. {@see request()} retries once in-process after a fixed 1s; the retry
     * ladder handles the rest.
     *
     * Public and static so the policy is one readable list that a test can
     * pin, rather than a condition buried in a response handler.
     */
    public static function isPermanentStatus(int $code): bool
    {
        return in_array($code, [400, 401, 403, 404], true);
    }

    /**
     * Returns the new page's ID on success, or null on failure.
     *
     * @param array<string, array<string,mixed>> $properties
     */
    public function createPage(string $databaseId, array $properties): ?string
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null || $databaseId === '') {
            // Name WHICH one is missing. The old combined wording ("Missing
            // token or database ID") sent a real investigation looking at the
            // database id when the token was the problem, and vice versa.
            $missing = $token === null
                ? ($databaseId === '' ? 'Notion token and database ID are' : 'Notion token is')
                : 'Notion database ID is';
            $this->setError(
                $missing . ' not configured; skipping API call. Connect Notion in Settings.',
                true
            );
            return null;
        }

        $body = ['parent' => ['database_id' => $databaseId], 'properties' => $properties];
        $response = $this->request('POST', self::ENDPOINT_PAGES, $token, $body);
        if (!$this->checkResponse($response, 'create page')) {
            return null;
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        $id = is_array($decoded) ? (string) ($decoded['id'] ?? '') : '';
        return $id !== '' ? $id : null;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function getDatabase(string $databaseId): ?array
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null || $databaseId === '') {
            return null;
        }
        $response = $this->request('GET', self::ENDPOINT_DATABASES . rawurlencode($databaseId), $token, null);
        if (!$this->checkResponse($response, 'schema fetch')) {
            return null;
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function updateDatabase(string $databaseId, array $payload): bool
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null || $databaseId === '') {
            return false;
        }
        $response = $this->request('PATCH', self::ENDPOINT_DATABASES . rawurlencode($databaseId), $token, $payload);
        return $this->checkResponse($response, 'update database');
    }

    /**
     * Returns up to `$limit` matching page IDs (newest first per Notion's default
     * sort). An empty list means no match; a single-element list is the normal
     * dedup case; 2+ entries means a dedup conflict the caller should surface.
     *
     * 🚨 Returns null when the QUERY ITSELF failed, and [] only when Notion
     * answered and had no rows. The two used to be the same empty array, and
     * the one caller — dedup — reads an empty answer as "this person is new".
     * So a 502 on the query endpoint (or a timeout) meant a second page for
     * someone who already had one, the original row never updated, and every
     * later submission logging a dedup_conflict against two rows that drift
     * apart. It reported 'created', so nothing looked wrong.
     *
     * @param array<string,mixed> $filter
     * @return list<string>|null
     */
    public function queryDatabase(string $databaseId, array $filter, int $limit = 5): ?array
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null || $databaseId === '') {
            return null;
        }
        $response = $this->request(
            'POST',
            self::ENDPOINT_DATABASES . rawurlencode($databaseId) . '/query',
            $token,
            ['filter' => $filter, 'page_size' => max(1, min($limit, 100))]
        );
        if (!$this->checkResponse($response, 'query database')) {
            return null;
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($decoded)) {
            // 2xx with a body we cannot read is a failure, not an empty result.
            return null;
        }
        if (empty($decoded['results']) || !is_array($decoded['results'])) {
            return [];
        }
        $out = [];
        foreach ($decoded['results'] as $result) {
            if (!is_array($result)) {
                continue;
            }
            $id = (string) ($result['id'] ?? '');
            if ($id !== '') {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Fetch a page's full property set. Used by SubmissionSyncer to read existing
     * aggregation columns (Forms Submitted, Submission Count) before merging on
     * dedup, since Notion's PATCH replaces rather than merges multi-select values.
     *
     * @return array<string,mixed>|null
     */
    public function getPage(string $pageId): ?array
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null || $pageId === '') {
            return null;
        }
        $response = $this->request('GET', self::ENDPOINT_PAGES . '/' . rawurlencode($pageId), $token, null);
        if (!$this->checkResponse($response, 'fetch page')) {
            return null;
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Every child block of a page or block, following Notion's pagination.
     *
     * 🔑 The read half of the plugin. Everything else here pushes WordPress data
     * OUT to Notion; the wiki tab (bundle-handshakes §2.11) needs a page's
     * CONTENT brought back in. Notion returns block children 100 at a time
     * behind a cursor, and a real wiki page — a class schedule, a retreat FAQ —
     * clears 100 easily, so a single un-paged request would silently render a
     * truncated page.
     *
     * ⚠ Bounded. A page whose blocks are pathological (or a cursor Notion keeps
     * handing back) must not loop forever inside a cron pass.
     *
     * @return list<array<string,mixed>>|null Null when the fetch failed, as
     *                                        distinct from a page with no blocks.
     */
    public function getBlockChildren(string $blockId, int $maxPages = 20): ?array
    {
        $this->clearLastError();
        $token = $this->requireToken();

        if ($token === null || $blockId === '') {
            return null;
        }

        $blocks = [];
        $cursor = null;
        $pages  = 0;

        do {
            $url = self::ENDPOINT_BLOCKS . rawurlencode($blockId) . '/children?page_size=100';
            if ($cursor !== null) {
                $url .= '&start_cursor=' . rawurlencode($cursor);
            }

            $response = $this->request('GET', $url, $token, null);

            if (!$this->checkResponse($response, 'fetch block children')) {
                return null;
            }

            $decoded = json_decode((string) wp_remote_retrieve_body($response), true);

            if (!is_array($decoded)) {
                return null;
            }

            foreach ((array) ($decoded['results'] ?? []) as $block) {
                if (is_array($block)) {
                    $blocks[] = $block;
                }
            }

            $cursor = ($decoded['has_more'] ?? false) === true
                ? (string) ($decoded['next_cursor'] ?? '')
                : null;

            if ($cursor === '') {
                $cursor = null;
            }

            $pages++;
        } while ($cursor !== null && $pages < $maxPages);

        return $blocks;
    }

    /**
     * @param array<string, array<string,mixed>> $properties
     */
    public function updatePage(string $pageId, array $properties): bool
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null || $pageId === '') {
            return false;
        }
        $response = $this->request(
            'PATCH',
            self::ENDPOINT_PAGES . '/' . rawurlencode($pageId),
            $token,
            ['properties' => $properties]
        );
        return $this->checkResponse($response, 'update page');
    }

    /**
     * Archive a page (Notion's API cannot hard-delete one; the studio empties
     * its trash). Used by the personal-data eraser.
     *
     * @since 0.55.0
     */
    public function archivePage(string $pageId): bool
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null || $pageId === '') {
            return false;
        }
        $response = $this->request(
            'PATCH',
            self::ENDPOINT_PAGES . '/' . rawurlencode($pageId),
            $token,
            ['archived' => true]
        );
        return $this->checkResponse($response, 'archive page');
    }

    /**
     * Search the workspace for pages the integration has access to.
     * Empty query returns the most recently edited pages.
     *
     * @return list<array{id:string, title:string, url:string}>
     */
    public function searchPages(string $query): array
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null) {
            $this->setError('Token not configured.', true);
            return [];
        }

        $body = [
            'filter'    => ['value' => 'page', 'property' => 'object'],
            'page_size' => 25,
        ];
        if ($query !== '') {
            $body['query'] = $query;
        }

        $response = $this->request('POST', self::ENDPOINT_SEARCH, $token, $body);
        if (!$this->checkResponse($response, 'search pages')) {
            return [];
        }

        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($decoded) || !isset($decoded['results']) || !is_array($decoded['results'])) {
            return [];
        }

        $out = [];
        foreach ($decoded['results'] as $result) {
            if (!is_array($result)) {
                continue;
            }
            if (($result['object'] ?? '') !== 'page') {
                continue;
            }
            if (($result['archived'] ?? false) === true) {
                continue;
            }
            $id = (string) ($result['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id'    => $id,
                'title' => $this->extractPageTitle($result),
                'url'   => self::safeNotionUrl($result['url'] ?? null),
            ];
        }
        return $out;
    }

    /**
     * Search the workspace for databases the integration/token has access to.
     * Empty query returns the most recently edited databases. Used by the
     * Settings DB picker so the user can choose a target without pasting an ID.
     *
     * @return list<array{id:string, title:string, url:string}>
     */
    public function searchDatabases(string $query): array
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null) {
            $this->setError('Token not configured.', true);
            return [];
        }

        $body = [
            'filter'    => ['value' => 'database', 'property' => 'object'],
            'page_size' => 50,
        ];
        if ($query !== '') {
            $body['query'] = $query;
        }

        $response = $this->request('POST', self::ENDPOINT_SEARCH, $token, $body);
        if (!$this->checkResponse($response, 'search databases')) {
            return [];
        }

        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($decoded) || !isset($decoded['results']) || !is_array($decoded['results'])) {
            return [];
        }

        $out = [];
        foreach ($decoded['results'] as $result) {
            if (!is_array($result)) {
                continue;
            }
            if (($result['object'] ?? '') !== 'database') {
                continue;
            }
            if (($result['archived'] ?? false) === true) {
                continue;
            }
            $id = (string) ($result['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id'    => $id,
                'title' => $this->extractDatabaseTitle($result),
                'url'   => self::safeNotionUrl($result['url'] ?? null),
            ];
        }
        return $out;
    }

    /**
     * A link from a search result, or '' if it isn't one we'd follow.
     *
     * The picker assigns this straight to an anchor's `href`, so a `javascript:`
     * value would be click-to-execute script inside wp-admin. In practice this
     * field is minted by Notion and is always an https://www.notion.so/ URL, so
     * reaching that needs a compromised API or a MITM — this is depth, not a
     * patched hole. Costing one comparison, it is worth not having to reason
     * about the remote end's good behaviour.
     */
    private static function safeNotionUrl(mixed $url): string
    {
        $url = is_string($url) ? $url : '';

        return str_starts_with($url, 'https://') ? $url : '';
    }

    /**
     * A database object exposes its name as a top-level `title` rich-text array
     * (unlike a page, whose title lives inside a `title`-typed property).
     *
     * @param array<string,mixed> $result
     */
    private function extractDatabaseTitle(array $result): string
    {
        $title = $result['title'] ?? null;
        if (is_array($title)) {
            $parts = [];
            foreach ($title as $segment) {
                if (is_array($segment) && isset($segment['plain_text'])) {
                    $parts[] = (string) $segment['plain_text'];
                }
            }
            $joined = trim(implode('', $parts));
            if ($joined !== '') {
                return $joined;
            }
        }
        return '(untitled database)';
    }

    /**
     * Creates a new Notion database under the given parent page. The database
     * starts with a title property ("Submission") plus the four system columns
     * the plugin uses (Form Name, Form ID, Submitted At, Source URL). All other
     * columns are auto-extended on first matching submission.
     *
     * Returns the new database ID on success, null on failure.
     */
    public function createDatabase(string $parentPageId, string $title): ?string
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null) {
            $this->setError('Token not configured.', true);
            return null;
        }
        if ($parentPageId === '' || $title === '') {
            $this->setError('Parent page and title are required.', true);
            return null;
        }

        $body = [
            'parent'     => ['type' => 'page_id', 'page_id' => $parentPageId],
            'title'      => [['type' => 'text', 'text' => ['content' => $title]]],
            'properties' => [
                'Submission'              => ['title'        => new \stdClass()],
                Plugin::SYS_FORM_NAME     => ['rich_text'    => new \stdClass()],
                Plugin::SYS_FORM_ID       => ['rich_text'    => new \stdClass()],
                Plugin::SYS_SUBMITTED_AT  => ['date'         => new \stdClass()],
                Plugin::SYS_SOURCE_URL    => ['url'          => new \stdClass()],
            ],
        ];

        $response = $this->request('POST', self::ENDPOINT_DB_CREATE, $token, $body);
        if (!$this->checkResponse($response, 'create database')) {
            return null;
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        $id = is_array($decoded) ? (string) ($decoded['id'] ?? '') : '';
        return $id !== '' ? $id : null;
    }

    /**
     * @param array<string,mixed> $result
     */
    private function extractPageTitle(array $result): string
    {
        $properties = (array) ($result['properties'] ?? []);
        foreach ($properties as $prop) {
            if (!is_array($prop) || ($prop['type'] ?? '') !== 'title') {
                continue;
            }
            $title = $prop['title'] ?? null;
            if (!is_array($title)) {
                continue;
            }
            $parts = [];
            foreach ($title as $segment) {
                if (is_array($segment) && isset($segment['plain_text'])) {
                    $parts[] = (string) $segment['plain_text'];
                }
            }
            $joined = trim(implode('', $parts));
            if ($joined !== '') {
                return $joined;
            }
        }
        return '(untitled)';
    }

    /**
     * @param list<array<string,mixed>> $blocks
     */
    /**
     * Append blocks to a page's body, in batches Notion will accept.
     *
     * ⚠ Notion caps `children` at 100 per request. One bullet per field, plus a
     * nested child per repeater row, clears 100 on a long form or a repeater
     * with many rows — and the whole call 400s, so the ENTIRE page body is
     * lost. It was lost quietly too: the single caller ignored the return, and
     * the submission still reported 'created'.
     *
     * A partial failure stops there rather than pressing on: the blocks are an
     * ordered transcript, and half of one in the wrong order is worse than a
     * short one plus the log row the caller now writes.
     */
    public function appendBlocks(string $pageId, array $blocks): bool
    {
        $this->clearLastError();
        $token = $this->requireToken();
        if ($token === null || $pageId === '' || $blocks === []) {
            return false;
        }

        foreach (array_chunk($blocks, self::MAX_BLOCKS_PER_REQUEST) as $batch) {
            $response = $this->request(
                'PATCH',
                self::ENDPOINT_BLOCKS . rawurlencode($pageId) . '/children',
                $token,
                ['children' => $batch]
            );

            if (!$this->checkResponse($response, 'append blocks')) {
                return false;
            }
        }

        return true;
    }

    private function requireToken(): ?string
    {
        $token = $this->tokenStore->get();
        return $token !== '' ? $token : null;
    }

    /**
     * Single request with one retry on transient failures (network errors, 429, 5xx).
     * The wait is a fixed 1s rather than Retry-After: this runs inside the
     * visitor's form submission (elementor_pro/forms/new_record), so a longer
     * wait stalls their response. A retry that still fails goes to JobRunner,
     * which waits properly.
     *
     * @param array<string,mixed>|null $body
     */
    private function request(string $method, string $url, string $token, ?array $body): mixed
    {
        $args = [
            'method'  => $method,
            'headers' => $this->headers($token),
            'timeout' => 15,
        ];
        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }

        $response = null;
        for ($attempt = 0; $attempt <= self::MAX_RETRIES; $attempt++) {
            $response = wp_remote_request($url, $args);
            if (!$this->isRetryable($response)) {
                return $response;
            }
            if ($attempt < self::MAX_RETRIES) {
                sleep(self::MAX_IN_PROCESS_DELAY);
            }
        }
        return $response;
    }

    private function isRetryable(mixed $response): bool
    {
        if (is_wp_error($response)) {
            return true;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        return $code === 429 || $code >= 500;
    }

    /**
     * @return array<string,string>
     */
    private function headers(string $token): array
    {
        return [
            'Authorization'  => 'Bearer ' . $token,
            'Notion-Version' => self::NOTION_VERSION,
            'Content-Type'   => 'application/json',
        ];
    }

    private function checkResponse(mixed $response, string $context): bool
    {
        if (is_wp_error($response)) {
            $this->setError(sprintf('%s HTTP error: %s', $context, $response->get_error_message()));
            return false;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            $body = (string) wp_remote_retrieve_body($response);
            $decoded = json_decode($body, true);
            $message = is_array($decoded) && isset($decoded['message'])
                ? (string) $decoded['message']
                : mb_substr($body, 0, 500);

            $this->setError(
                sprintf('%s returned %d: %s', $context, $code, $message),
                self::isPermanentStatus($code),
                $code
            );
            return false;
        }
        return true;
    }

    private function setError(string $message, bool $permanent = false, int $status = 0): void
    {
        $this->lastError = $message;
        $this->lastErrorPermanent = $permanent;
        $this->lastStatus = $status;
        DebugLog::error($message);
    }
}
