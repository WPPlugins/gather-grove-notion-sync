<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Api;

/**
 * Gather Grove Pulse → Notion. Keeps one row per member current with their
 * lifecycle state — `bundle-handshakes.md` §2.N+4.
 *
 * ## 🔑 Why this is an upsert and not a submission
 *
 * Every other adapter here records something that HAPPENED: a form was
 * submitted, an order was placed. A member's pipeline stage is not an event, it
 * is a current value — so this goes through `Api::upsert_row()` rather than
 * `Api::record()`. Written as submissions, a member's row would accumulate a
 * page body of "Stage: Lead / Stage: Lead / Stage: Member" forever, and would
 * not merge at all on a site with form dedup switched off (which is the
 * default).
 *
 * ## ⚠ It reads nothing out of Pulse
 *
 * The projection arrives ON the event. Pulse owns upsert semantics per the
 * handshake, and a consumer reaching into Pulse's tables to work out what a
 * summary IS would be exactly the direct-sibling-SQL coupling ADR 0012
 * Decision 2 forbids. This adapter maps a payload; it does not query anything.
 *
 * ## The debounce lives upstream
 *
 * Pulse fires at most once per member per five minutes, with a trailing fire so
 * the final state always arrives. Nothing here needs to rate-limit — and
 * nothing here should, because a second limiter would silently drop the
 * trailing fire that exists precisely to correct the first one.
 *
 * @since 0.51.0
 */
final class PulseIntegration extends AbstractIntegration
{
    /** The event Pulse emits. Settled in core 2026-09-03. */
    private const HOOK = 'gather_grove/pulse/member_summary_changed';

    /** The form id member rows are upserted under; EmailChangeSync routes by it too. */
    public const FORM_ID = 'pulse-members';

    public function id(): string
    {
        return 'pulse';
    }

    public function label(): string
    {
        return 'Gather Grove Pulse';
    }

    public function isAvailable(): bool
    {
        return class_exists('\\GatherGrove\\Pulse\\Plugin');
    }

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'handle'], 10, 3);
    }

    /**
     * @param array<string,mixed> $summary
     */
    public function handle(mixed $memberId, mixed $summary, mixed $reason = ''): void
    {
        if (!is_array($summary)) {
            return;
        }

        $email = trim((string) ($summary['email'] ?? ''));

        // ⚠ No email, no upsert. Email is the column this matches on, and an
        // upsert with nothing to match on would append a new row every pass —
        // the one outcome it must never produce. Api::upsert_row() would refuse
        // it anyway; refusing here keeps a pointless write out of the log.
        if ($email === '') {
            return;
        }

        $row = ['Email' => $email];

        $name = trim((string) ($summary['name'] ?? ''));
        if ($name !== '') {
            $row['Name'] = $name;
        }

        // Lists stay lists — Api::upsert_row turns an array into a Notion
        // multi-select, which is what a set of tags or pipeline positions is.
        foreach (['Tags' => 'tags', 'Pipeline Stage' => 'stages'] as $column => $key) {
            $values = $summary[$key] ?? null;

            if (is_array($values) && $values !== []) {
                $row[$column] = array_values(array_map('strval', $values));
            }
        }

        foreach (['Last Activity' => 'last_activity_at', 'First Touch' => 'first_touch', 'Last Touch' => 'last_touch'] as $column => $key) {
            $value = $summary[$key] ?? null;

            if (is_string($value) && $value !== '') {
                $row[$column] = $value;
            }
        }

        Api::upsert_row([
            'source'  => $this->id(),
            'formId'  => self::FORM_ID,
            // The stable source label. The member's name is the row's title,
            // never its form name — see Api::upsert_row().
            'formName' => $this->label(),
            'matchOn' => 'Email',
            'row'     => $row,
            'title'   => $name !== '' ? $name : $email,
        ]);
    }
}
