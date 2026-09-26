<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Sync;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\BackfillRunner;
use GatherGrove\NotionSync\ColumnRenamer;
use GatherGrove\NotionSync\DatabaseRouter;
use GatherGrove\NotionSync\FormDefinitionResolver;
use GatherGrove\NotionSync\FormRegistry;
use GatherGrove\NotionSync\Logger;
use GatherGrove\NotionSync\NotionClient;
use GatherGrove\NotionSync\Plugin;
use GatherGrove\NotionSync\SchemaManager;
use GatherGrove\NotionSync\SyncedSubmissions;
use GatherGrove\NotionSync\SubmissionSyncer;
use GatherGrove\NotionSync\TokenStore;

/**
 * Public write entry point: force a (re)sync for one Elementor form, or a
 * single submission within it, returning aggregate counts + duration.
 *
 * This is the surface Gather Grove Companion's NotionSync ability pack drives
 * for its `TriggerSync` ability (Companion Sprint 2B.2). It's a thin
 * orchestration wrapper over the existing {@see BackfillRunner} write path —
 * no sync logic lives here, only the chunk loop, the optional single-entry
 * re-sync, and the bounded result shape.
 *
 * Semantics:
 *   - `run($form_id)` — pushes any of that form's not-yet-synced submissions to
 *     Notion. Already-synced rows are skipped (idempotent; this is "sync
 *     pending", not "re-push everything").
 *   - `run($form_id, $entry_id)` — additionally forces the one submission to be
 *     re-pushed by evicting it from the local synced cache first. Notion-side
 *     dedup still applies, so the re-push lands as `updated` (or `skipped`).
 *
 * No capability checks happen here; callers verify caps — see docs/PUBLIC_API.md.
 *
 * @gg-cross-plugin-facade — no in-repo caller by design; bin/check-orphans.php
 *   exempts it on this tag.
 */
final class Trigger
{
    /** Submissions read per chunk while draining the form. */
    private const CHUNK_SIZE = 50;

    /** Hard ceiling on chunk iterations — a backstop against a runaway loop. */
    private const MAX_CHUNKS = 1000;

    /**
     * How long one run() may spend before it stops and reports where it got to.
     *
     * 🚨 MAX_CHUNKS alone is not a limit on anything a server cares about. At
     * 50 rows a chunk it permits 50 000 submissions and up to 200 000 blocking
     * Notion calls inside ONE PHP request — this is a published API a sibling
     * plugin calls, so the caller need not be a human watching a progress bar.
     * Wall clock is the budget that actually matches what runs out.
     */
    private const MAX_SECONDS = 20.0;

    /**
     * How many error strings the loop accumulates before it stops collecting.
     *
     * ⚠ The RETURNED payload was always capped (`array_slice(…, 0, 20)` in
     * result()); what was unbounded is the array built along the way — ten per
     * chunk across up to a thousand chunks is ten thousand strings held to
     * report twenty. Comfortably above the twenty that survive, so the cap is
     * invisible to callers.
     */
    private const MAX_ERRORS = 50;

    /** @var callable(int, int, list<string>): array */
    private $chunkProcessor;

    /**
     * @param callable(int, int, list<string>): array $chunkProcessor A
     *        BackfillRunner::processChunk-shaped callable: (offset, limit,
     *        onlyFormIds) → the processChunk result array. Injected so the
     *        orchestration is testable without a live Notion connection.
     */
    public function __construct(callable $chunkProcessor)
    {
        $this->chunkProcessor = $chunkProcessor;
    }

    /**
     * Force a (re)sync for a form (and optionally one entry within it).
     *
     * @param string   $form_id  Elementor form/widget id (stored VARCHAR — a
     *                           string, not an int). Empty string is a no-op.
     * @param int|null $entry_id Optional Elementor submission id to force-resync.
     *
     * @return array{
     *   form_id: string, entry_id: ?int, processed: int, created: int,
     *   updated: int, skipped: int, failed: int, synced: int,
     *   errors: list<string>, duration_ms: int,
     * }
     */
    public static function run(string $form_id, ?int $entry_id = null): array
    {
        return self::withDefaultRunner()->execute($form_id, $entry_id);
    }

    /**
     * Assemble the same backfill object graph {@see Plugin::boot()} wires, and
     * return a Trigger that drives its processChunk(). Kept in lock-step with
     * boot()'s wiring — if that graph changes, this must too.
     */
    private static function withDefaultRunner(): self
    {
        $tokenStore      = new TokenStore();
        $client          = new NotionClient($tokenStore);
        $schemaManager   = new SchemaManager($client);
        $formRegistry    = new FormRegistry();
        $logger          = new Logger();
        $databaseRouter  = new DatabaseRouter();
        $columnRenamer   = new ColumnRenamer();
        $syncer          = new SubmissionSyncer($client, $schemaManager, $logger, $columnRenamer);
        $formDefinitions = new FormDefinitionResolver();
        $runner          = new BackfillRunner($syncer, $formRegistry, $formDefinitions, $databaseRouter);

        return new self(
            static fn (int $offset, int $limit, array $onlyFormIds): array =>
                $runner->processChunk($offset, $limit, $onlyFormIds)
        );
    }

    /**
     * @return array{
     *   form_id: string, entry_id: ?int, processed: int, created: int,
     *   updated: int, skipped: int, failed: int, synced: int,
     *   errors: list<string>, duration_ms: int,
     * }
     */
    public function execute(string $form_id, ?int $entry_id = null): array
    {
        $start = microtime(true);

        $totals = [
            'processed' => 0,
            'created'   => 0,
            'updated'   => 0,
            'skipped'   => 0,
            'failed'    => 0,
            'errors'    => [],
        ];

        if ($form_id === '') {
            return $this->result($form_id, $entry_id, $totals, $start);
        }

        // Force one entry to be re-pushed by evicting it from the local
        // "already synced" cache the backfill loop consults to skip work.
        if ($entry_id !== null && $entry_id > 0) {
            SyncedSubmissions::forget($entry_id);
        }

        $offset = 0;
        $chunks = 0;
        do {
            $chunk = ($this->chunkProcessor)($offset, self::CHUNK_SIZE, [$form_id]);

            $totals['processed'] += (int) ($chunk['processed'] ?? 0);
            $totals['created']   += (int) ($chunk['created'] ?? 0);
            $totals['updated']   += (int) ($chunk['updated'] ?? 0);
            $totals['skipped']   += (int) ($chunk['skipped'] ?? 0);
            $totals['failed']    += (int) ($chunk['failed'] ?? 0);
            foreach ((array) ($chunk['errors'] ?? []) as $error) {
                if (count($totals['errors']) < self::MAX_ERRORS) {
                    $totals['errors'][] = (string) $error;
                }
            }

            $offset = (int) ($chunk['nextOffset'] ?? $offset);
            $done   = (bool) ($chunk['done'] ?? true);
            $chunks++;
        } while (
            !$done
            && $chunks < self::MAX_CHUNKS
            && (microtime(true) - $start) < self::MAX_SECONDS
        );

        return $this->result($form_id, $entry_id, $totals, $start);
    }

    /**
     * @param array{
     *   processed: int, created: int, updated: int, skipped: int, failed: int,
     *   errors: list<string>,
     * } $totals
     *
     * @return array{
     *   form_id: string, entry_id: ?int, processed: int, created: int,
     *   updated: int, skipped: int, failed: int, synced: int,
     *   errors: list<string>, duration_ms: int,
     * }
     */
    private function result(string $form_id, ?int $entry_id, array $totals, float $start): array
    {
        return [
            'form_id'     => $form_id,
            'entry_id'    => $entry_id,
            'processed'   => $totals['processed'],
            'created'     => $totals['created'],
            'updated'     => $totals['updated'],
            'skipped'     => $totals['skipped'],
            'failed'      => $totals['failed'],
            'synced'      => $totals['created'] + $totals['updated'],
            'errors'      => array_slice($totals['errors'], 0, 20),
            'duration_ms' => (int) round((microtime(true) - $start) * 1000),
        ];
    }
}
