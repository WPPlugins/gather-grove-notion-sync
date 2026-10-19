<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Integrations\WebhookEndpoint;

/**
 * What a host move does to Sync for Notion, told to core's site-identity
 * notices (core site-identity spec §2, §3.2; core ≥ 0.81.0, the move report
 * ≥ 0.85.0). Hook names only, so this is inert until a core that fires them
 * is the one running.
 *
 * - **Keys changed** (`gather_grove/site/key_dependents`): the Notion token is
 *   encrypted with a key from AUTH_KEY, so new wp-config.php keys leave it
 *   unreadable. The row appears only while the stored token really fails to
 *   decrypt, and goes away once it is pasted again, reconnected, or the old
 *   keys are copied back.
 * - **Address changed** (`gather_grove/site/url_changed`): the one thing an
 *   outside service holds by this site's address is the incoming webhook
 *   (`/ingest`), and the services that post to it (Zapier, Make, a script) are
 *   set up by hand, so the report asks a person to update them. The Notion
 *   connection itself does not depend on the address: the OAuth broker is
 *   given the return address on every connect, and Notion calls nothing here.
 */
final class SiteChanges
{
    public const FILTER_KEY_DEPENDENTS = 'gather_grove/site/key_dependents';
    public const ACTION_URL_CHANGED    = 'gather_grove/site/url_changed';
    public const FILTER_URL_DEPENDENTS = 'gather_grove/site/url_dependents';

    /** The last move's result, for the report. Not autoloaded. */
    public const OPTION_MOVE = 'gather_grove_notion_sync_site_move';

    public function __construct(
        private readonly TokenStore $tokenStore,
        private readonly Admin\AdminContext $ctx
    ) {
    }

    public function register(): void
    {
        add_filter(self::FILTER_KEY_DEPENDENTS, [$this, 'keyDependents']);
        add_action(self::ACTION_URL_CHANGED, [$this, 'onUrlChanged'], 10, 2);
        add_filter(self::FILTER_URL_DEPENDENTS, [$this, 'urlDependents']);
    }

    /**
     * @param mixed $rows Rows from core and other plugins.
     * @return array<int, mixed>
     */
    public function keyDependents($rows): array
    {
        $rows = is_array($rows) ? $rows : [];

        if ($this->tokenStore->isUnreadable()) {
            $rows[] = [
                'label'   => __('Sync for Notion: the Notion connection (nothing is reaching Notion until you connect again)', 'gather-grove-notion-sync'),
                'fix_url' => $this->settingsUrl('general'),
                'keys'    => TokenStore::keyConstants(),
            ];
        }

        return $rows;
    }

    /**
     * A person confirmed the new address. Nothing here can be re-pointed by
     * the plugin, so this only records what to tell them.
     */
    public function onUrlChanged($old, $new): void
    {
        if (!WebhookEndpoint::isEnabled()) {
            delete_option(self::OPTION_MOVE);
            return;
        }

        $newUrl = WebhookEndpoint::url(); // rest_url() already answers the new address.
        update_option(
            self::OPTION_MOVE,
            [
                'old_url' => self::onOldAddress($newUrl, (string) $old, (string) $new),
                'new_url' => $newUrl,
                'at'      => time(),
            ],
            false
        );
    }

    /**
     * @param mixed $rows Rows from core and other plugins.
     * @return array<int, mixed>
     */
    public function urlDependents($rows): array
    {
        $rows  = is_array($rows) ? $rows : [];
        $moved = get_option(self::OPTION_MOVE, null);

        if (!is_array($moved) || (string) ($moved['new_url'] ?? '') === '') {
            return $rows;
        }

        $rows[] = [
            'label'   => sprintf(
                /* translators: %s: the incoming webhook's new address. */
                __('Sync for Notion incoming webhook: update anything that posts to it (Zapier, Make, a script) to %s', 'gather-grove-notion-sync'),
                (string) $moved['new_url']
            ),
            'status'  => 'todo',
            'detail'  => (string) ($moved['old_url'] ?? '') !== ''
                ? sprintf(
                    /* translators: %s: the incoming webhook's old address. */
                    __('They still post to the old address, %s, and nothing they send reaches Notion. The secret is unchanged.', 'gather-grove-notion-sync'),
                    (string) $moved['old_url']
                )
                : '',
            'fix_url' => $this->settingsUrl('sources'),
        ];

        return $rows;
    }

    /**
     * The same address on the old site: `$url` (built at the new address) with
     * its leading new address swapped for the old one. '' when it does not start
     * with the new address (a filtered rest_url(), say).
     */
    public static function onOldAddress(string $url, string $old, string $new): string
    {
        $old = rtrim($old, '/');
        $new = rtrim($new, '/');
        if ($old === '' || $new === '' || stripos($url, $new) !== 0) {
            return '';
        }

        return $old . substr($url, strlen($new));
    }

    private function settingsUrl(string $tab): string
    {
        return add_query_arg(['page' => $this->ctx->pageSlug, 'tab' => $tab], $this->ctx->baseUrl());
    }
}
