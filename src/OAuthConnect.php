<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin-side half of the Notion OAuth "Connect" flow.
 *
 * The heavy lifting (client secret, code→token exchange, fixed redirect URI) lives in a
 * broker hosted on gathergrove.io — a *public* Notion integration can't ship its secret
 * inside a distributed plugin. This class only ever talks to that broker:
 *
 *   1. start    — bounce the admin's browser to the broker, which forwards to Notion consent.
 *   2. callback — the broker bounces back with a single-use handoff code; we redeem it
 *                 server-to-server for the actual long-lived token and store it via TokenStore.
 *   3. disconnect — clear the token + workspace label (leaves DB ID + mappings intact).
 *
 * CSRF: a per-user `site_state` nonce round-trips through a transient (the broker echoes it
 * back unchanged), so a forged callback can't connect an attacker's workspace.
 *
 * The manual internal-integration path (Settings token field) stays fully supported as a
 * self-hoster fallback — this is purely additive.
 */
final class OAuthConnect
{
    public const ACTION_START      = 'gather_grove_notion_sync_oauth_start';
    public const ACTION_CALLBACK   = 'gather_grove_notion_sync_oauth_callback';
    public const ACTION_DISCONNECT = 'gather_grove_notion_sync_oauth_disconnect';

    private const STATE_TRANSIENT_PREFIX = 'gather_grove_notion_sync_oauth_state_';
    private const STATE_TTL              = 600; // 10 min
    private const DEFAULT_BROKER         = 'https://gathergrove.io/wp-json/gg-notion-oauth/v1';

    public function __construct(
        private readonly TokenStore $tokenStore,
        private readonly Admin\AdminContext $ctx
    ) {
    }

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION_START, [$this, 'handleStart']);
        add_action('admin_post_' . self::ACTION_CALLBACK, [$this, 'handleCallback']);
        add_action('admin_post_' . self::ACTION_DISCONNECT, [$this, 'handleDisconnect']);
    }

    /**
     * Base URL of the OAuth broker. Overridable via the GG_NOTION_OAUTH_BROKER constant so
     * self-hosters / dev can point at their own broker (no trailing slash).
     */
    public static function brokerBase(): string
    {
        $base = defined('GG_NOTION_OAUTH_BROKER') ? (string) constant('GG_NOTION_OAUTH_BROKER') : self::DEFAULT_BROKER;
        return rtrim($base, '/');
    }

    /**
     * Whether the current connection was established via OAuth (i.e. we have stored
     * workspace metadata). A manual token alone does not count as "connected via OAuth".
     * Neither does a token this site can no longer decrypt (its wp-config.php keys
     * changed): the workspace label is still there, but nothing reaches Notion.
     */
    public function isConnected(): bool
    {
        $ws = $this->workspace();
        return $this->tokenStore->isSet() && !$this->tokenStore->isUnreadable() && $ws !== null && ($ws['name'] ?? '') !== '';
    }

    /**
     * @return array{name:string, id:string, connected_at:int}|null
     */
    public function workspace(): ?array
    {
        $raw = get_option(Plugin::OPTION_OAUTH_WORKSPACE, null);
        if (!is_array($raw) || ($raw['name'] ?? '') === '') {
            return null;
        }
        return [
            'name'         => (string) $raw['name'],
            'id'           => (string) ($raw['id'] ?? ''),
            'connected_at' => (int) ($raw['connected_at'] ?? 0),
        ];
    }

    /**
     * Step 1: mint a CSRF nonce, stash it, and bounce to the broker /start endpoint.
     */
    public function handleStart(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Forbidden', 'gather-grove-notion-sync'), esc_html__('Forbidden', 'gather-grove-notion-sync'), ['response' => 403]);
        }
        check_admin_referer(self::ACTION_START);

        $siteState = bin2hex(random_bytes(16));
        set_transient($this->stateKey(), $siteState, self::STATE_TTL);

        // The broker echoes return_to verbatim, so the callback's nonce rides on it.
        $returnTo = add_query_arg(
            [
                'action'   => self::ACTION_CALLBACK,
                '_wpnonce' => wp_create_nonce(self::ACTION_CALLBACK),
            ],
            admin_url('admin-post.php')
        );
        $startUrl = add_query_arg(
            [
                'return_to' => rawurlencode($returnTo),
                's'         => rawurlencode($siteState),
            ],
            self::brokerBase() . '/start'
        );

        // Off-site (broker host) — wp_safe_redirect would reject it.
        wp_redirect($startUrl); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
        exit;
    }

    /**
     * Step 2: the broker bounced us back. Verify the CSRF nonce, redeem the handoff code
     * server-to-server, store the token, and redirect to Settings with a notice.
     */
    public function handleCallback(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Forbidden', 'gather-grove-notion-sync'), esc_html__('Forbidden', 'gather-grove-notion-sync'), ['response' => 403]);
        }

        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field((string) wp_unslash($_GET['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, self::ACTION_CALLBACK)) {
            $this->redirectToSettings('oauth_failed', 'state_mismatch');
        }

        // Single-use: the state minted into a per-user transient at start.
        $expected = get_transient($this->stateKey());
        delete_transient($this->stateKey());
        $got = isset($_GET['s']) ? sanitize_text_field((string) wp_unslash($_GET['s'])) : '';

        if (!is_string($expected) || $expected === '' || !hash_equals($expected, $got)) {
            $this->redirectToSettings('oauth_failed', 'state_mismatch');
        }

        $brokerError = isset($_GET['gg_notion_error']) ? sanitize_text_field((string) wp_unslash($_GET['gg_notion_error'])) : '';
        if ($brokerError !== '') {
            $this->redirectToSettings('oauth_failed', $brokerError);
        }

        $handoff = isset($_GET['gg_notion_handoff']) ? sanitize_text_field((string) wp_unslash($_GET['gg_notion_handoff'])) : '';
        if ($handoff === '') {
            $this->redirectToSettings('oauth_failed', 'no_handoff');
        }

        $redeemed = $this->redeem($handoff);
        if ($redeemed === null) {
            $this->redirectToSettings('oauth_failed', 'redeem_failed');
        }

        $token = (string) ($redeemed['access_token'] ?? '');
        if ($token === '') {
            $this->redirectToSettings('oauth_failed', 'empty_token');
        }

        $this->tokenStore->set($token);

        // ?? not ?: — the key may be absent, and ?: on a missing key warns.
        $workspaceName = (string) ($redeemed['workspace_name'] ?? '');

        update_option(Plugin::OPTION_OAUTH_WORKSPACE, [
            'name'         => $workspaceName !== '' ? $workspaceName : __('your workspace', 'gather-grove-notion-sync'),
            'id'           => (string) ($redeemed['workspace_id'] ?? ''),
            'connected_at' => time(),
        ], false);

        $this->redirectToSettings('oauth_ok');
    }

    /**
     * Disconnect: clear the token + workspace label only. DB ID, per-form routing,
     * column renames and all other config are deliberately preserved.
     */
    public function handleDisconnect(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Forbidden', 'gather-grove-notion-sync'), esc_html__('Forbidden', 'gather-grove-notion-sync'), ['response' => 403]);
        }
        check_admin_referer(self::ACTION_DISCONNECT);

        $this->tokenStore->clear();
        delete_option(Plugin::OPTION_OAUTH_WORKSPACE);

        $this->redirectToSettings('oauth_disconnected');
    }

    /**
     * Server-to-server redeem of the single-use handoff code for the token payload.
     *
     * @return array<string,mixed>|null
     */
    private function redeem(string $handoff): ?array
    {
        $response = wp_remote_post(self::brokerBase() . '/redeem', [
            'timeout' => 15,
            'body'    => ['handoff' => $handoff],
        ]);
        if (is_wp_error($response)) {
            DebugLog::error('OAuth redeem HTTP error: ' . $response->get_error_message());
            return null;
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            // Status only. A 2xx body carries the Notion access token, and a
            // broker that returns one with an error status would write it
            // straight into the site's error log in plain text.
            DebugLog::error('OAuth redeem returned HTTP ' . $code);
            return null;
        }
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        return is_array($decoded) ? $decoded : null;
    }

    private function stateKey(): string
    {
        return self::STATE_TRANSIENT_PREFIX . get_current_user_id();
    }

    /**
     * @param string $msg   value for ?gather_grove_notion_sync_msg (Settings::maybeShowNotice handles it)
     * @param string $error optional detail appended as ?gather_grove_notion_sync_err
     */
    private function redirectToSettings(string $msg, string $error = ''): void
    {
        $args = [
            'page'               => $this->ctx->pageSlug,
            'tab'                => 'general',
            'gather_grove_notion_sync_msg' => $msg,
        ];
        if ($error !== '') {
            $args['gather_grove_notion_sync_err'] = $error;
        }
        wp_safe_redirect(add_query_arg($args, $this->ctx->baseUrl()));
        exit;
    }
}
