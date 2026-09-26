<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

use GatherGrove\Core\Support\Logger as CoreLogger;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The plugin's diagnostic log — a thin delegator over the shared
 * `GatherGrove\Core\Support\Logger`, the same shape Booking uses.
 *
 * This is NOT {@see Logger}, which is the studio-facing activity table on the
 * Activity tab. This one writes to the PHP error log for the site owner: errors
 * and warnings always, info and debug only under `WP_DEBUG`. Contexts are
 * redacted by core (`token`, `secret`, `key`-shaped keys are masked), so an
 * API failure can be logged without the credential riding along.
 *
 * Why the indirection: the WordPress.org review flags every bare `error_log()`
 * in plugin code (`docs/wporg-compliance-standard.md` §4). One sink with a
 * gating policy is the answer, not five ad-hoc calls.
 *
 * @since 0.51.3
 */
final class DebugLog
{
    private const CHANNEL = 'Notion Sync';

    /** @param array<string,mixed> $context */
    public static function error(string $message, array $context = []): void
    {
        CoreLogger::error($message, $context, self::CHANNEL);
    }

    /** @param array<string,mixed> $context */
    public static function warning(string $message, array $context = []): void
    {
        CoreLogger::warning($message, $context, self::CHANNEL);
    }

    /** @param array<string,mixed> $context */
    public static function info(string $message, array $context = []): void
    {
        CoreLogger::info($message, $context, self::CHANNEL);
    }

    /** @param array<string,mixed> $context */
    public static function debug(string $message, array $context = []): void
    {
        CoreLogger::debug($message, $context, self::CHANNEL);
    }
}
