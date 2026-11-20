<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Makes a broken Notion connection LOUD.
 *
 * 🚨 Why this exists: on a live site the wp-config.php keys changed, the saved
 * token stopped decrypting, and 1,065 syncs failed over ten weeks. Every one
 * was written to the Activity log, and nobody opens the Activity log. The
 * only other signal was the Setup tab, which nobody had a reason to visit.
 *
 * So every sync outcome passes through {@see note()}, which keeps a run of
 * consecutive failures. Once the run is a real outage (see {@see isTripped()})
 * the site's admin gets ONE email, every wp-admin screen shows a notice to
 * people who can fix it, and Site Health reports it as critical. The next
 * successful sync clears all three.
 *
 * A healthy site writes nothing: a success only touches the option when there
 * is a run to clear, so the happy path costs one autoload-free option read.
 */
final class SyncHealth
{
    /** Not autoloaded. `{streak, first_at, last_at, error, status, immediate, alerted_at}` while failing; absent when healthy. */
    public const OPTION = Plugin::OPTION_SYNC_HEALTH;

    /** Consecutive failures that count as an outage when no single one proves it. */
    public const STREAK_THRESHOLD = 5;

    /** How long a still-failing site waits before it is emailed again. */
    public const REMIND_AFTER = 7 * 86400;

    /** Filter: `( list<string> $emails )` — who gets the outage email. Defaults to the site admin email. */
    public const FILTER_RECIPIENTS = 'gather_grove/notion_sync/alert_recipients';

    private const ERROR_MAX = 300;

    private const SITE_HEALTH_TEST = 'gather_grove_notion_sync_connection';

    /** @var array<string,mixed>|null */
    private ?array $state = null;

    public function __construct(
        private readonly TokenStore $tokenStore,
        private readonly Admin\AdminContext $ctx
    ) {
    }

    public function register(): void
    {
        add_action('admin_notices', [$this, 'renderNotice']);
        add_filter('site_status_tests', [$this, 'addSiteHealthTest']);
    }

    /**
     * Record one sync's outcome.
     *
     * `skipped` (nothing to send) says nothing about the connection either way,
     * so it neither extends nor clears a run.
     */
    public function note(string $result, NotionClient $client): void
    {
        if ($result === 'created' || $result === 'updated') {
            if ($this->state() !== []) {
                $this->state = [];
                delete_option(self::OPTION);
            }
            return;
        }

        if ($result !== 'failed') {
            return;
        }

        $now    = time();
        $state  = $this->state();
        $status = $client->lastStatus();
        $state  = [
            'streak'     => (int) ($state['streak'] ?? 0) + 1,
            'first_at'   => (int) ($state['first_at'] ?? $now) ?: $now,
            'last_at'    => $now,
            'error'      => mb_substr((string) ($client->getLastError() ?? ''), 0, self::ERROR_MAX),
            'status'     => $status,
            // Sticky within a run: one 401 proves the connection is broken even
            // if a later failure in the same run is an ordinary timeout.
            'immediate'  => (bool) ($state['immediate'] ?? false) || $this->provesOutage($client),
            'alerted_at' => (int) ($state['alerted_at'] ?? 0),
        ];

        if (self::trippedBy($state) && $this->alertDue($state, $now)) {
            if ($this->sendAlert($state)) {
                $state['alerted_at'] = $now;
            }
        }

        $this->state = $state;
        update_option(self::OPTION, $state, false);
    }

    /**
     * Is Notion unreachable right now, as far as this site can tell?
     *
     * True when the saved token no longer decrypts, whether or not anything
     * has tried to sync since: that state can only end in failure.
     */
    public function isTripped(): bool
    {
        return $this->tokenStore->isUnreadable() || self::trippedBy($this->state());
    }

    /** @return array<string,mixed> The current failure run; empty when healthy. */
    public function state(): array
    {
        if ($this->state === null) {
            $stored      = get_option(self::OPTION, []);
            $this->state = is_array($stored) ? $stored : [];
        }

        return $this->state;
    }

    public function renderNotice(): void
    {
        if (!current_user_can('manage_options') || !$this->isTripped()) {
            return;
        }

        printf(
            '<div class="notice notice-error" role="alert"><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a></p></div>',
            esc_html__('Sync for Notion has stopped working.', 'gather-grove-notion-sync'),
            esc_html($this->explanation()),
            esc_url($this->fixUrl()),
            esc_html($this->tokenStore->isUnreadable()
                ? __('Reconnect Notion', 'gather-grove-notion-sync')
                : __('Open Sync for Notion', 'gather-grove-notion-sync'))
        );
    }

    /**
     * @param mixed $tests
     * @return mixed
     */
    public function addSiteHealthTest($tests)
    {
        if (!is_array($tests)) {
            return $tests;
        }

        $tests['direct'][self::SITE_HEALTH_TEST] = [
            'label' => __('Sync for Notion connection', 'gather-grove-notion-sync'),
            'test'  => [$this, 'siteHealthResult'],
        ];

        return $tests;
    }

    /** @return array<string,mixed> */
    public function siteHealthResult(): array
    {
        $result = [
            'label'       => __('Sync for Notion is reaching Notion', 'gather-grove-notion-sync'),
            'status'      => 'good',
            'badge'       => ['label' => __('Sync for Notion', 'gather-grove-notion-sync'), 'color' => 'blue'],
            'description' => '<p>' . esc_html__('Recent submissions reached your Notion database.', 'gather-grove-notion-sync') . '</p>',
            'actions'     => '',
            'test'        => self::SITE_HEALTH_TEST,
        ];

        if (!$this->isTripped()) {
            return $result;
        }

        $result['label']       = __('Sync for Notion can’t reach Notion', 'gather-grove-notion-sync');
        $result['status']      = 'critical';
        $result['badge']['color'] = 'red';
        $result['description'] = '<p>' . esc_html($this->explanation()) . '</p>';
        $result['actions']     = sprintf('<p><a href="%s">%s</a></p>', esc_url($this->fixUrl()), esc_html__('Fix it in Sync for Notion', 'gather-grove-notion-sync'));

        return $result;
    }

    /**
     * One plain sentence: what is broken, since when, and what to do.
     */
    public function explanation(): string
    {
        $state = $this->state();
        $count = (int) ($state['streak'] ?? 0);
        $since = (int) ($state['first_at'] ?? 0);

        if ($this->tokenStore->isUnreadable()) {
            $what = __('This site’s security keys (in wp-config.php) changed, so the saved Notion connection can no longer be read. Connect to Notion again on the Setup tab.', 'gather-grove-notion-sync');
        } else {
            $what = match ((int) ($state['status'] ?? 0)) {
                401     => __('Notion no longer accepts the saved connection (it was revoked or expired). Connect to Notion again on the Setup tab.', 'gather-grove-notion-sync'),
                403, 404 => __('Notion can’t find the database, or the connection no longer has access to it. Check it is still shared with the Gather Grove connection in Notion.', 'gather-grove-notion-sync'),
                default => __('The Activity tab shows each failure and its error.', 'gather-grove-notion-sync'),
            };
        }

        if ($count < 1 || $since < 1) {
            return $what;
        }

        return sprintf(
            /* translators: 1: number of failed syncs, 2: date and time of the first failure, 3: what to do. */
            _n(
                '%1$s sync has failed since %2$s and nothing is reaching Notion. %3$s',
                '%1$s syncs in a row have failed since %2$s and nothing is reaching Notion. %3$s',
                $count,
                'gather-grove-notion-sync'
            ),
            number_format_i18n($count),
            wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $since),
            $what
        );
    }

    /** @param array<string,mixed> $state */
    private static function trippedBy(array $state): bool
    {
        $streak = (int) ($state['streak'] ?? 0);

        return $streak >= self::STREAK_THRESHOLD || ($streak > 0 && (bool) ($state['immediate'] ?? false));
    }

    /**
     * Failures that prove the connection itself is broken, rather than one
     * request or one moment: the token is gone or unreadable, Notion rejects
     * it, or the database is gone or unshared. Every later sync will fail the
     * same way, so there is no reason to wait for a run.
     *
     * A 400 is deliberately not here: it is one payload the schema rejected,
     * and the next submission usually goes through.
     */
    private function provesOutage(NotionClient $client): bool
    {
        if ($this->tokenStore->isUnreadable()) {
            return true;
        }

        $status = $client->lastStatus();
        if (in_array($status, [401, 403, 404], true)) {
            return true;
        }

        // Permanent with no HTTP status = no token or no database configured.
        return $status === 0 && $client->lastErrorIsPermanent();
    }

    /** @param array<string,mixed> $state */
    private function alertDue(array $state, int $now): bool
    {
        $alertedAt = (int) ($state['alerted_at'] ?? 0);

        return $alertedAt === 0 || $now - $alertedAt >= self::REMIND_AFTER;
    }

    /** @param array<string,mixed> $state */
    private function sendAlert(array $state): bool
    {
        $recipients = apply_filters(self::FILTER_RECIPIENTS, [(string) get_option('admin_email')]);
        $recipients = array_values(array_filter(array_map('strval', is_array($recipients) ? $recipients : []), 'is_email'));
        if ($recipients === []) {
            return false;
        }

        $this->state = $state;
        $site        = wp_specialchars_decode((string) get_option('blogname'), ENT_QUOTES);

        $subject = sprintf(
            /* translators: %s: site name. */
            __('[%s] Sync for Notion has stopped working', 'gather-grove-notion-sync'),
            $site
        );

        $lines = [
            __('Form submissions and other records from your website are not reaching your Notion database.', 'gather-grove-notion-sync'),
            '',
            $this->explanation(),
        ];
        $error = (string) ($state['error'] ?? '');
        if ($error !== '') {
            $lines[] = '';
            /* translators: %s: the last error message from Notion. */
            $lines[] = sprintf(__('Last error: %s', 'gather-grove-notion-sync'), $error);
        }
        $lines[] = '';
        /* translators: %s: link to the Sync for Notion settings. */
        $lines[] = sprintf(__('Fix it here: %s', 'gather-grove-notion-sync'), $this->fixUrl());
        $lines[] = '';
        $lines[] = __('Once the next sync succeeds, the warning clears by itself. If it is still failing in a week, you will get one more reminder.', 'gather-grove-notion-sync');

        return (bool) wp_mail($recipients, $subject, implode("\n", $lines));
    }

    private function fixUrl(): string
    {
        $tab = ($this->tokenStore->isUnreadable() || in_array((int) ($this->state()['status'] ?? 0), [401, 403, 404], true))
            ? 'general'
            : 'activity';

        return add_query_arg(['page' => $this->ctx->pageSlug, 'tab' => $tab], $this->ctx->baseUrl());
    }
}
