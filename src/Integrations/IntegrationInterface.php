<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Contract for an inbound data source that pushes records into Notion through
 * the shared `Api::record()` pipeline (dedup, column-extension, retry, log).
 *
 * Each integration is a thin adapter: it detects whether its host platform is
 * active, hooks that platform's submission/order event, maps the event to the
 * normalized payload shape (see Api / docs/PUBLIC_API.md), and hands it off.
 * It never reimplements schema/dedup/log logic.
 *
 * This interface is plugin-local today; `ecosystem-conventions.md` §10 marks
 * `Integrations\IntegrationInterface` as a candidate for extraction into
 * gather-grove-core so sibling plugins can register sources uniformly.
 */
interface IntegrationInterface
{
    /**
     * Stable slug, also used as the activity-log `source` tag (e.g. 'cf7').
     * Lowercase, no spaces.
     */
    public function id(): string;

    /** Human label for the admin "Connected sources" list (e.g. 'Contact Form 7'). */
    public function label(): string;

    /** True when the host platform is active on this site. */
    public function isAvailable(): bool;

    /**
     * Hook into the platform's submission/order events. Called once on boot,
     * only when isAvailable() is true.
     */
    public function register(): void;
}
