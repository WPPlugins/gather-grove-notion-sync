<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Api;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * Universal incoming-webhook endpoint: any external service (Zapier, Make, n8n,
 * a custom script) can POST JSON and have it land in Notion through the shared
 * syncer.
 *
 *   POST /wp-json/gather-grove/notion-sync/v1/ingest
 *   Header: X-GG-Webhook-Secret: <secret>   (header only — a query-string
 *   secret lands in access logs and Referer headers)
 *   Body (either shape):
 *     { "formId": "leads", "formName": "Website Leads",
 *       "fields": [ { "title": "Email", "value": "a@b.co", "type": "email" } ] }
 *     { "formId": "leads", "data": { "Email": "a@b.co", "Name": "Ada" } }
 *
 * Secure by default: disabled unless a secret is configured, either via the
 * `GATHER_GROVE_NOTION_SYNC_WEBHOOK_SECRET` constant (wp-config) or the
 * `gather_grove_notion_sync_webhook_secret` option. No secret → 403.
 *
 * The option holds a SHA-256 of the secret, never the secret — see
 * {@see authorize()}.
 */
final class WebhookEndpoint
{
    public const REST_NAMESPACE = 'gather-grove/notion-sync/v1';
    public const OPTION_SECRET   = 'gather_grove_notion_sync_webhook_secret';

    /**
     * Marks an option value as a hash rather than the secret itself.
     *
     * Same shape as TokenStore's `enc:v1:` prefix, and for the same reason: an
     * unprefixed value is a legacy plaintext secret, so an install that
     * generated one before this version keeps working and is upgraded in place
     * the first time it authenticates (see {@see authorize()}).
     */
    private const HASH_PREFIX = 'sha256:v1:';

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/ingest', [
            'methods'             => 'POST',
            'callback'            => [$this, 'ingest'],
            'permission_callback' => [$this, 'authorize'],
        ]);
    }

    /** Whether the endpoint accepts anything: a secret is set (constant or option). */
    public static function isEnabled(): bool
    {
        return self::secretConstant() !== null || (string) get_option(self::OPTION_SECRET, '') !== '';
    }

    /** The address callers post to, at the site's current address. */
    public static function url(): string
    {
        return rest_url(self::REST_NAMESPACE . '/ingest');
    }

    /** The value the option should hold for a given secret. */
    public static function hashForStorage(string $secret): string
    {
        return self::HASH_PREFIX . hash('sha256', $secret);
    }

    /**
     * The wp-config constant holding the secret, if a site defines one.
     *
     * 🔑 The pre-0.52 name (`GG_…`) is still read. A studio put it in
     * wp-config.php by hand, and a plugin update cannot edit that file, so
     * dropping the old name would quietly turn their webhook off.
     */
    public static function secretConstant(): ?string
    {
        $current = 'GATHER_GROVE_NOTION_SYNC_WEBHOOK_SECRET';
        foreach ([$current, 'GG_' . substr($current, strlen('GATHER_GROVE_'))] as $name) {
            if (defined($name)) {
                return $name;
            }
        }
        return null;
    }

    /**
     * Resolve the configured secret as stored (constant wins over option).
     *
     * The constant is returned verbatim: it lives in wp-config.php, not the
     * database, so hashing it would buy nothing and would break every install
     * already using it.
     */
    private function stored(): string
    {
        $constant = self::secretConstant();
        if ($constant !== null) {
            return (string) constant($constant);
        }
        return (string) get_option(self::OPTION_SECRET, '');
    }

    /**
     * Constant-time check of the presented secret against what is configured.
     *
     * The endpoint only ever needs to VERIFY this secret — the admin screen
     * shows it once at generation and never redisplays it — so the database
     * holds a SHA-256 of it rather than the secret itself. That closes the gap
     * with the plugin's own stated threat model: the Notion token is encrypted
     * at rest against DB-only leaks (a dumped staging clone, SQL injection in
     * another plugin), and this secret grants write access to the very same
     * Notion workspace.
     *
     * A 403 says the same thing whether or not a secret is configured, so an
     * unauthenticated caller cannot use the endpoint to learn that.
     */
    public function authorize(WP_REST_Request $request): bool|WP_Error
    {
        $denied   = new WP_Error('gather_grove_notion_sync_webhook_forbidden', 'Invalid webhook secret.', ['status' => 403]);
        $stored   = $this->stored();
        $provided = (string) $request->get_header('x_gg_webhook_secret');

        if ($stored === '' || $provided === '') {
            return $denied;
        }

        if (str_starts_with($stored, self::HASH_PREFIX)) {
            return hash_equals($stored, self::hashForStorage($provided)) ? true : $denied;
        }

        // Legacy plaintext, from before the secret was hashed at rest. Compare
        // as it was stored, then upgrade it in place now that the plaintext is
        // in hand — the same lazy migration TokenStore does for its token.
        if (!hash_equals($stored, $provided)) {
            return $denied;
        }

        if (self::secretConstant() === null) {
            update_option(self::OPTION_SECRET, self::hashForStorage($provided), false);
        }

        return true;
    }

    public function ingest(WP_REST_Request $request): WP_REST_Response
    {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            return new WP_REST_Response(['error' => 'Body must be a JSON object.'], 400);
        }

        $formId   = (string) ($body['formId'] ?? 'webhook');
        $formName = (string) ($body['formName'] ?? $formId);
        $fields   = $this->fieldsFrom($body);

        if ($fields === []) {
            return new WP_REST_Response(['error' => 'No fields. Provide "fields" (list) or "data" (object).'], 400);
        }

        $result = Api::record([
            'formId'      => $formId,
            'formName'    => $formName,
            'fields'      => $fields,
            'source'      => 'webhook',
            'submittedAt' => time(),
        ]);

        $status = $result === 'disabled' ? 503 : ($result === 'failed' ? 502 : 200);
        return new WP_REST_Response(['result' => $result], $status);
    }

    /**
     * Accept either an explicit normalized `fields` list or a flat `data` map.
     *
     * @param array<string,mixed> $body
     * @return list<array{id:string,title:string,type:string,multiple:bool,value:mixed}>
     */
    private function fieldsFrom(array $body): array
    {
        $out = [];

        if (isset($body['fields']) && is_array($body['fields'])) {
            foreach ($body['fields'] as $i => $field) {
                if (!is_array($field)) {
                    continue;
                }
                $title = trim((string) ($field['title'] ?? $field['name'] ?? ''));
                if ($title === '') {
                    continue;
                }
                $value = $field['value'] ?? '';
                $out[] = [
                    'id'       => (string) ($field['id'] ?? $title),
                    'title'    => $title,
                    'type'     => (string) ($field['type'] ?? 'text'),
                    'multiple' => !empty($field['multiple']) || is_array($value),
                    'value'    => $value,
                ];
            }
            return $out;
        }

        if (isset($body['data']) && is_array($body['data'])) {
            foreach ($body['data'] as $label => $value) {
                $title = trim((string) $label);
                if ($title === '') {
                    continue;
                }
                $out[] = [
                    'id'       => $title,
                    'title'    => $title,
                    'type'     => 'text',
                    'multiple' => is_array($value),
                    'value'    => $value,
                ];
            }
        }

        return $out;
    }
}
