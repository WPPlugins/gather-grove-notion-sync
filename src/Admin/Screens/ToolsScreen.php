<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin\Screens;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\Core\Async\DeadLetterLog;
use GatherGrove\NotionSync\Admin\AdminContext;
use GatherGrove\NotionSync\Admin\Screen;
use GatherGrove\NotionSync\Admin\Ui;
use GatherGrove\NotionSync\BackfillRunner;
use GatherGrove\NotionSync\DatabaseRouter;
use GatherGrove\NotionSync\FormDefinitionResolver;
use GatherGrove\NotionSync\FormInspector;
use GatherGrove\NotionSync\FormRegistry;
use GatherGrove\NotionSync\Logger;
use GatherGrove\NotionSync\Plugin;
use GatherGrove\NotionSync\SchemaManager;
use GatherGrove\NotionSync\SubmissionSyncer;

/**
 * The Tools tab: verify the connection, send a test row, drain the retry
 * ladder, backfill history.
 *
 * The widest of the split screens, and deliberately so — these are the things
 * an operator does TO the sync rather than settings they configure, and they
 * share the diagnostics vocabulary (a form, a database, a schema, a result).
 *
 * @since 0.48.0
 */
final class ToolsScreen extends Screen
{
    private const SYNC_ACTION = 'gather_grove_notion_sync_refresh_schema';

    public function __construct(
        AdminContext $ctx,
        private readonly SchemaManager $schemaManager,
        private readonly DatabaseRouter $databaseRouter,
        private readonly BackfillRunner $backfillRunner,
        private readonly FormInspector $formInspector,
        private readonly FormRegistry $formRegistry,
        private readonly FormDefinitionResolver $formDefinitions,
        private readonly SubmissionSyncer $syncer,
        private readonly Logger $logger,
    ) {
        parent::__construct($ctx);
    }

    public function register(): void
    {
        add_action('admin_post_' . self::SYNC_ACTION, [$this, 'handleRefreshSchema']);
        add_action('wp_ajax_gather_grove_notion_sync_test_row', [$this, 'ajaxTestRow']);
        add_action('wp_ajax_gather_grove_notion_sync_retry_clear', [$this, 'ajaxRetryClear']);
        add_action('wp_ajax_gather_grove_notion_sync_backfill_chunk', [$this, 'ajaxBackfillChunk']);
        add_action('wp_ajax_gather_grove_notion_sync_backfill_reset', [$this, 'ajaxBackfillReset']);
    }

    public function ajaxRetryClear(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_retry');

        // Scope the clear to this plugin's hook so a co-installed GG plugin's
        // dead-lettered jobs in the shared core table are left untouched.
        DeadLetterLog::clear(Plugin::RETRY_HOOK);
        wp_send_json_success(DeadLetterLog::counts(Plugin::RETRY_HOOK));
    }


    public function ajaxTestRow(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_test_row');

        $formId = isset($_POST['form_id']) ? sanitize_text_field((string) wp_unslash($_POST['form_id'])) : '';

        if ($formId !== '') {
            $databaseId = $this->databaseRouter->resolve($formId);
            $payload    = $this->buildTestPayloadForForm($formId);
            if ($payload === null) {
                wp_send_json_error('Form definitions for ' . $formId . ' not found. Submit a real entry once and try again.');
            }
        } else {
            $databaseId = $this->databaseRouter->defaultDatabaseId();
            $payload    = [
                'formId'       => 'plugin-test-row',
                'formName'     => 'Plugin Test',
                'fields'       => [
                    ['id' => 'email',   'title' => 'Email',   'type' => 'email',    'value' => 'test@example.com'],
                    ['id' => 'name',    'title' => 'Name',    'type' => 'text',     'value' => 'Plugin Test User'],
                    ['id' => 'message', 'title' => 'Message', 'type' => 'textarea', 'value' => 'Test row from the Notion Sync diagnostic tool. Safe to delete.'],
                ],
                'sourceUrl'    => $this->ctx->baseUrl() . '?page=' . $this->ctx->pageSlug,
                'submittedAt'  => time(),
                // ⚠ Not 'live'. A live-sourced failure is handed to the retry
                // ladder, so a test row that failed because Notion was briefly
                // down would come back up to twelve hours later and write a real
                // "Plugin Test" page into the customer's database. A diagnostic
                // is a thing you watch the result of; it does not get a second
                // go behind your back. 'backfill' is already excluded from
                // enqueueing for the same class of reason.
                'source'       => 'backfill',
                'submissionId' => null,
            ];
        }

        if ($databaseId === '') {
            wp_send_json_error('No database configured for this form (no per-form override and no default).');
        }

        $result = $this->syncer->sync($databaseId, $payload);

        // Pull pageId from the freshly-recorded log entry (the syncer records right before returning).
        $recent  = $this->logger->recent(1);
        $pageId  = $recent !== [] ? (string) ($recent[0]->notion_page_id ?? '') : '';
        $error   = $result === 'failed' ? ($this->syncer->getLastError() ?? 'unknown error') : null;
        $url     = $pageId !== '' ? 'https://www.notion.so/' . str_replace('-', '', $pageId) : '';

        wp_send_json_success([
            'action'      => $result,
            'page_id'     => $pageId,
            'notion_url'  => $url,
            'error'       => $error,
            'database_id' => $databaseId,
        ]);
    }


    public function ajaxBackfillChunk(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_backfill');

        $offset = isset($_POST['offset']) ? max(0, (int) $_POST['offset']) : 0;
        $limit  = 25;

        $onlyFormIds = [];
        if (isset($_POST['only_form_ids']) && is_array($_POST['only_form_ids'])) {
            // sanitize_text_field() returns '' for a nested array, so a
            // malformed entry drops out at the filter below.
            $ids         = array_map('sanitize_text_field', (array) wp_unslash($_POST['only_form_ids']));
            $onlyFormIds = array_values(array_unique(array_filter($ids, static fn($id): bool => $id !== '')));
        }

        $result = $this->backfillRunner->processChunk($offset, $limit, $onlyFormIds);
        wp_send_json_success($result);
    }

    public function ajaxBackfillReset(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_backfill');

        $this->backfillRunner->reset();
        wp_send_json_success(['ok' => true]);
    }

    /**
     * Loads the .gg-notion-sync-* admin stylesheet + the StyleBridge palette overrides
     * only on this plugin's own settings page. Hooked via admin_enqueue_scripts.
     *
     * Tokens + admin-chrome are vendored from `gather-grove-core` per the
     * convention in `ecosystem-conventions.md` §7 — categorized
     * `--gg-color-*` tokens flow in via `tokens/tokens.css`, and the
     * shared WP-chrome theming sweep in `components/admin-chrome.css`
     * scopes to `body.gg-admin` (added by filterAdminBodyClass).
     */


    public function handleRefreshSchema(): void
    {
        $this->requireAdmin();
        check_admin_referer(self::SYNC_ACTION);

        $this->formDefinitions->clearCache();

        $allDbs = $this->databaseRouter->allDatabaseIds();
        $now    = time();

        if ($allDbs === []) {
            update_option(Plugin::OPTION_LAST_CONNECTION_TEST, [
                'ok'        => false,
                'tested_at' => $now,
                'message'   => __('No database configured (set a default database ID or per-form override).', 'gather-grove-notion-sync'),
                'props'     => 0,
                'databases' => [],
            ], false);
            wp_safe_redirect(add_query_arg(['page' => $this->ctx->pageSlug, 'tab' => 'tools', 'gather_grove_notion_sync_msg' => 'sync_failed'], $this->ctx->baseUrl()));
            exit;
        }

        $perDb        = [];
        $okCount      = 0;
        $totalProps   = 0;
        $errors       = [];
        foreach ($allDbs as $dbId) {
            $this->schemaManager->clearCache($dbId);
            $schema = $this->schemaManager->refresh($dbId);
            if ($schema === null) {
                $err = $this->schemaManager->getLastError() ?? __('Unknown error', 'gather-grove-notion-sync');
                $perDb[$dbId] = ['ok' => false, 'props' => 0, 'error' => $err];
                $errors[]     = sprintf('%s — %s', DatabaseRouter::shortId($dbId), $err);
            } else {
                $count        = count($schema['properties'] ?? []);
                $perDb[$dbId] = ['ok' => true, 'props' => $count, 'error' => null];
                $okCount++;
                $totalProps  += $count;
            }
        }

        $total = count($allDbs);
        if ($okCount === $total) {
            $ok      = true;
            $message = sprintf(
                /* translators: 1: databases connected, e.g. "3 databases". 2: combined property count, e.g. "12 properties". */
                __('Connected to %1$s. Combined: %2$s.', 'gather-grove-notion-sync'),
                sprintf(
                    /* translators: %s: number of databases. */
                    _n('%s database', '%s databases', $total, 'gather-grove-notion-sync'),
                    number_format_i18n($total)
                ),
                sprintf(
                    /* translators: %s: number of Notion properties (columns). */
                    _n('%s property', '%s properties', $totalProps, 'gather-grove-notion-sync'),
                    number_format_i18n($totalProps)
                )
            );
        } elseif ($okCount === 0) {
            $ok      = false;
            $message = sprintf(
                /* translators: %s: list of per-database failures, separated by a middot. */
                __('All databases failed: %s', 'gather-grove-notion-sync'),
                implode(' · ', $errors)
            );
        } else {
            $ok      = false;
            $message = sprintf(
                /* translators: 1: number of databases connected. 2: total databases. 3: list of failures. */
                __('Connected to %1$s of %2$s. Failures: %3$s', 'gather-grove-notion-sync'),
                number_format_i18n($okCount),
                number_format_i18n($total),
                implode(' · ', $errors)
            );
        }

        update_option(Plugin::OPTION_LAST_CONNECTION_TEST, [
            'ok'        => $ok,
            'tested_at' => $now,
            'message'   => $message,
            'props'     => $totalProps,
            'databases' => $perDb,
        ], false);

        $args = ['page' => $this->ctx->pageSlug, 'tab' => 'tools', 'gather_grove_notion_sync_msg' => $ok ? 'sync_ok' : 'sync_failed', 'props' => $totalProps];
        wp_safe_redirect(add_query_arg($args, $this->ctx->baseUrl()));
        exit;
    }

    /**
     * Inline leaf-drop brand mark, matched to gather-grove-booking's admin
     * menu icon. Rendered inline next to the page heading so the plugin
     * reads as a Gather Grove sibling product. The fill colour uses the
     * `--gg-primary` CSS variable so studio rebrands cascade through.
     */


    private function buildTestPayloadForForm(string $formId): ?array
    {
        $defined = $this->formInspector->forms();
        $formMeta = null;
        foreach ($defined as $f) {
            if ($f['id'] === $formId) {
                $formMeta = $f;
                break;
            }
        }
        if ($formMeta === null) {
            return null;
        }
        $inspectorFields = $this->formInspector->fields($formId);
        if ($inspectorFields === []) {
            return null;
        }

        $fields = [];
        foreach ($inspectorFields as $f) {
            // Skipped fields still get included in the payload so the syncer
            // can decide via PropertyMapper. SubmissionSyncer drops them.
            $fields[] = [
                'id'       => (string) $f['id'],
                'title'    => (string) $f['label'],
                'type'     => (string) $f['elementor_type'],
                'value'    => $this->sampleValueFor((string) $f['elementor_type'], (string) $f['label']),
                'multiple' => false,
            ];
        }

        return [
            'formId'       => $formId,
            'formName'     => (string) $formMeta['name'],
            'fields'       => $fields,
            'sourceUrl'    => $this->ctx->baseUrl() . '?page=' . $this->ctx->pageSlug,
            'submittedAt'  => time(),
            'source'       => 'live',
            'submissionId' => null,
        ];
    }

    /**
     * Produces a sensible sample value for a given Elementor field type.
     * Used by the Diagnostics preview and the per-form test payload so the
     * generated submission writes something that looks plausible in Notion
     * (e.g. an actual valid email for email fields, a parseable date for
     * date fields). Email fields always return `test@example.com` so
     * repeated tests dedup-merge into a single row.
     *
     * ⚠ Deliberately NOT translated. These values are written into Notion as
     * the test row's data, so translating them would make the row that lands
     * depend on the admin's locale — and the Diagnostics preview has to show
     * what will actually be written, not a localised description of it.
     */
    private function sampleValueFor(string $elementorType, string $label): string
    {
        return match ($elementorType) {
            'email'                     => 'test@example.com',
            'tel'                       => '+1-555-0123',
            'url'                       => 'https://example.com',
            'number'                    => '42',
            'date'                      => gmdate('Y-m-d'),
            'time'                      => '14:30',
            'select', 'radio'           => 'Sample option',
            'checkbox'                  => 'Yes',
            'acceptance'                => '1',
            'file', 'upload'            => '',
            'textarea'                  => 'Sample message from the diagnostic preview. Safe to delete.',
            default                     => 'Sample ' . $label,
        };
    }


    public function render(): void
    {
        ?>
        <?php Ui::cardOpen(__('Connection & schema', 'gather-grove-notion-sync')); ?>
            <p class="gg-card__help"><?php echo esc_html__('Pings the Notion API and refreshes the cached schema. Use this to verify credentials and pick up columns you\'ve added or renamed in Notion. The schema is cached for one hour otherwise.', 'gather-grove-notion-sync'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::SYNC_ACTION); ?>" />
                <?php wp_nonce_field(self::SYNC_ACTION); ?>
                <?php submit_button(__('Test connection & refresh schema', 'gather-grove-notion-sync'), 'secondary', 'submit', false); ?>
            </form>
        <?php Ui::cardClose(); ?>

        <?php Ui::cardOpen(__('Backfill historical submissions', 'gather-grove-notion-sync')); ?>
            <?php $this->renderBackfillSection(); ?>
        <?php Ui::cardClose(); ?>

        <?php Ui::cardOpen(__('Diagnostics', 'gather-grove-notion-sync')); ?>
            <?php $this->renderDiagnosticsSection(); ?>
        <?php Ui::cardClose(); ?>

        <?php Ui::cardOpen(__('Retry queue', 'gather-grove-notion-sync')); ?>
            <?php $this->renderRetryQueueSection(); ?>
        <?php Ui::cardClose(); ?>
        <?php
    }

    private function renderDiagnosticsSection(): void
    {
        $defaultDb = $this->databaseRouter->defaultDatabaseId();
        $forms     = $this->formInspector->forms();
        // Read-only routing: `test_form` only preselects the dropdown.
        $selected  = isset($_GET['test_form']) ? sanitize_text_field((string) wp_unslash($_GET['test_form'])) : '';
        $validIds  = array_column($forms, 'id');
        if ($selected !== '' && !in_array($selected, $validIds, true)) {
            $selected = '';
        }
        ?>
        <p class="gg-card__help"><?php echo esc_html__('Sends a fake submission through the full sync pipeline. Pick a form to test its real field-by-field mapping (overrides, rename map, dedup), or leave on the generic test row to verify the connection. Repeated tests dedup-merge into one row when dedup is enabled.', 'gather-grove-notion-sync'); ?></p>

        <form method="get" action="" class="gg-notion-sync-diagnostics-picker">
            <input type="hidden" name="page" value="<?php echo esc_attr($this->ctx->pageSlug); ?>" />
            <input type="hidden" name="tab" value="tools" />
            <label for="ns-test-form" class="gg-notion-sync-diagnostics-picker__label"><?php echo esc_html__('Test row source:', 'gather-grove-notion-sync'); ?></label>
            <select id="ns-test-form" name="test_form" onchange="this.form.submit()">
                <option value=""><?php echo esc_html__('— generic test row (3 fields) —', 'gather-grove-notion-sync'); ?></option>
                <?php foreach ($forms as $form) : ?>
                    <option value="<?php echo esc_attr((string) $form['id']); ?>" <?php selected($selected, (string) $form['id']); ?>>
                        <?php echo esc_html((string) $form['name']); ?> · <?php printf(
                            /* translators: %s: number of fields on the form. */
                            esc_html(_n('%s field', '%s fields', (int) $form['field_count'], 'gather-grove-notion-sync')),
                            esc_html(number_format_i18n((int) $form['field_count']))
                        ); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <noscript><button type="submit" class="button"><?php echo esc_html__('Update preview', 'gather-grove-notion-sync'); ?></button></noscript>
        </form>

        <?php if ($selected !== '') :
            $previewFields = $this->formInspector->fields($selected);
            $previewDb     = $this->databaseRouter->resolve($selected);
            $formName      = '';
            foreach ($forms as $f) {
                if ($f['id'] === $selected) {
                    $formName = (string) $f['name'];
                    break;
                }
            }
        ?>
            <h4 class="gg-notion-sync-diagnostics-preview__title"><?php echo esc_html__('Preview — what would land in Notion', 'gather-grove-notion-sync'); ?></h4>
            <div class="gg-notion-sync-meta">
                <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Form:', 'gather-grove-notion-sync'); ?> <strong><?php echo esc_html($formName); ?></strong></span>
                <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Database:', 'gather-grove-notion-sync'); ?> <strong><?php
                    echo $previewDb !== ''
                        ? esc_html(DatabaseRouter::shortId($previewDb))
                        : '<em>' . esc_html__('none configured for this form — test will fail', 'gather-grove-notion-sync') . '</em>';
                ?></strong></span>
            </div>
            <?php if ($previewFields === []) : ?>
                <?php Ui::emptyState(
                    __('Nothing cached for this form yet', 'gather-grove-notion-sync'),
                    __('Submit a real entry once, or refresh Elementor\'s stored data, then come back and the mapping preview will fill in.', 'gather-grove-notion-sync'),
                    '',
                    true
                ); ?>
            <?php else : ?>
                <?php Ui::tableOpen([
                    __('Field', 'gather-grove-notion-sync'),
                    __('Notion column', 'gather-grove-notion-sync'),
                    __('Type', 'gather-grove-notion-sync'),
                    __('Sample value', 'gather-grove-notion-sync'),
                ]); ?>
                        <?php foreach ($previewFields as $f) :
                            $sample = $this->sampleValueFor((string) $f['elementor_type'], (string) $f['label']);
                            $isSkipped = $f['scope'] === 'skip';
                        ?>
                            <tr<?php echo $isSkipped ? ' class="is-skipped"' : ''; ?>>
                                <td>
                                    <strong><?php echo esc_html((string) $f['label']); ?></strong>
                                    <br /><span class="gg-notion-sync-mono"><?php echo esc_html((string) $f['id']); ?></span>
                                </td>
                                <td>
                                    <?php if ($isSkipped) : ?>
                                        <em><?php echo esc_html__('skipped (not written)', 'gather-grove-notion-sync'); ?></em>
                                    <?php else : ?>
                                        <strong><?php echo esc_html((string) $f['computed_name']); ?></strong>
                                    <?php endif; ?>
                                </td>
                                <td><span class="gg-notion-sync-mono"><?php echo esc_html($isSkipped ? '—' : (string) $f['notion_type_plugin']); ?></span></td>
                                <td><?php echo $isSkipped ? '<em>—</em>' : '<code>' . esc_html($sample) . '</code>'; ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php Ui::tableClose(); ?>
            <?php endif; ?>
        <?php endif; ?>

        <p class="gg-notion-sync-diagnostics-actions">
            <button type="button" class="button button-secondary" id="ns-test-row-btn" data-form-id="<?php echo esc_attr($selected); ?>" <?php disabled($defaultDb === '' && $selected === ''); ?>><?php
                echo $selected !== ''
                    ? esc_html__('Send test row for selected form', 'gather-grove-notion-sync')
                    : esc_html__('Send test row', 'gather-grove-notion-sync');
            ?></button>
            <span id="ns-test-row-status" style="margin-left:10px;"></span>
        </p>
        <?php if ($defaultDb === '' && $selected === '') : ?>
            <?php Ui::emptyState(
                __('Set a default database first', 'gather-grove-notion-sync'),
                __('The test row needs somewhere to land. Choose a default database on the Setup tab.', 'gather-grove-notion-sync'),
                '',
                true
            ); ?>
        <?php endif; ?>
        <?php
    }

    /**
     * The Connection card at the top of the General tab. Renders the one-click
     * "Connect to Notion" OAuth button (via the gathergrove.io broker) when not
     * connected, or the connected-workspace summary + Disconnect when connected.
     * Standalone <form>s posting to admin-post.php — it can't live inside the
     * options.php settings form below it.
     */


    private function renderRetryQueueSection(): void
    {
        // Retries ride the core async JobRunner now (Action Scheduler). Live
        // re-attempts and their schedule are visible under Tools → Scheduled
        // Actions; this card surfaces only the jobs that exhausted every retry
        // and were dead-lettered, scoped to this plugin's hook.
        $counts = DeadLetterLog::counts(Plugin::RETRY_HOOK);
        $dead   = (int) ($counts['dead'] ?? 0);
        $recent = DeadLetterLog::recent(10, Plugin::RETRY_HOOK);
        ?>
        <p class="gg-card__help"><?php $this->help(__('Failed Notion writes are retried automatically with backoff (1m → 5m → 30m → 2h → 12h, up to 5 attempts). A write that still fails is parked here as <code>dead</code> so nothing is silently lost. Clear once you\'ve fixed the root cause (an expired token, a deleted database, a schema mismatch).', 'gather-grove-notion-sync')); ?></p>
        <div class="gg-notion-sync-meta">
            <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Dead:', 'gather-grove-notion-sync'); ?> <strong><?php echo esc_html(number_format_i18n($dead)); ?></strong></span>
        </div>
        <p>
            <button type="button" class="button" id="ns-retry-clear" <?php disabled($dead === 0); ?>><?php echo esc_html__('Clear dead-letters', 'gather-grove-notion-sync'); ?></button>
            <span id="ns-retry-status" style="margin-left:10px;"></span>
        </p>
        <?php if ($recent !== []) : ?>
            <details style="margin-top:8px;">
                <summary style="cursor:pointer;"><?php printf(
                    /* translators: %s: number of dead-lettered writes listed. */
                    esc_html__('Dead-lettered writes (%s)', 'gather-grove-notion-sync'),
                    esc_html(number_format_i18n(count($recent)))
                ); ?></summary>
                <?php Ui::tableOpen([
                    __('Created', 'gather-grove-notion-sync'),
                    __('Form', 'gather-grove-notion-sync'),
                    __('Attempts', 'gather-grove-notion-sync'),
                    __('Last error', 'gather-grove-notion-sync'),
                ]); ?>
                        <?php
                        foreach ($recent as $row) :
                            // args were enqueued as [ $databaseId, $payload ]; pull the
                            // form name/id out of the payload for a human-readable row.
                            $args     = json_decode((string) ($row->args ?? '[]'), true);
                            $payload  = is_array($args) && isset($args[1]) && is_array($args[1]) ? $args[1] : [];
                            $formName = (string) ($payload['formName'] ?? '');
                            $formId   = (string) ($payload['formId'] ?? '');
                        ?>
                            <tr>
                                <td><?php echo esc_html((string) $row->created_at); ?></td>
                                <td>
                                    <?php echo esc_html($formName !== '' ? $formName : '—'); ?>
                                    <?php if ($formId !== '') : ?>
                                        <br /><code><?php echo esc_html($formId); ?></code>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo (int) $row->attempts; ?></td>
                                <td><code style="font-size:11px;"><?php echo esc_html((string) ($row->last_error ?? '')); ?></code></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php Ui::tableClose(); ?>
            </details>
        <?php endif; ?>
        <?php
    }

    private function renderBackfillSection(): void
    {
        $available  = $this->backfillRunner->submissionsAvailable();
        $totalRows  = $available ? $this->backfillRunner->totalCount() : 0;
        $syncedRows = $this->backfillRunner->syncedCount();

        if (!$available) {
            Ui::emptyState(
                __('Nothing to backfill from yet', 'gather-grove-notion-sync'),
                __('Elementor Pro stores form submissions only when you switch that on. Enable it under <strong>Elementor → Submissions</strong>, then come back — everything already collected will be here waiting.', 'gather-grove-notion-sync')
            );
            return;
        }
        $knownForms = $this->formRegistry->all();
        ?>
        <p class="gg-card__help"><?php $this->help(__('Syncs existing submissions from Elementor\'s storage into Notion. Already-synced rows are skipped on re-runs. Dedup applies if enabled on the <strong>Setup</strong> tab.', 'gather-grove-notion-sync')); ?></p>
        <div class="gg-notion-sync-meta">
            <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Stored submissions:', 'gather-grove-notion-sync'); ?> <strong><?php echo esc_html(number_format_i18n($totalRows)); ?></strong></span>
            <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Already synced:', 'gather-grove-notion-sync'); ?> <strong><?php echo esc_html(number_format_i18n($syncedRows)); ?></strong></span>
        </div>

        <p>
            <label for="ns-backfill-scope" style="display:block;font-weight:600;margin-bottom:4px;"><?php echo esc_html__('Scope', 'gather-grove-notion-sync'); ?></label>
            <select id="ns-backfill-scope" style="min-width:280px;">
                <option value="all"><?php echo esc_html__('All forms (respect sync settings above)', 'gather-grove-notion-sync'); ?></option>
                <option value="only"><?php echo esc_html__('Only the forms I select below', 'gather-grove-notion-sync'); ?></option>
            </select>
        </p>
        <div id="ns-backfill-only-wrap" style="display:none;margin-bottom:12px;">
            <?php if ($knownForms === []) : ?>
                <?php Ui::emptyState(
                __('No forms discovered yet', 'gather-grove-notion-sync'),
                __('Submit at least one form, or run <strong>Test Connection &amp; Refresh Schema</strong>, so the plugin can discover your form IDs — then come back and pick which ones to backfill.', 'gather-grove-notion-sync'),
                '',
                true
            ); ?>
            <?php else : ?>
                <p style="margin:0 0 4px 0;"><label for="ns-backfill-only" style="font-weight:600;"><?php echo esc_html__('Forms to backfill', 'gather-grove-notion-sync'); ?></label></p>
                <select id="ns-backfill-only" multiple size="<?php echo (int) min(8, max(3, count($knownForms))); ?>" style="min-width:380px;">
                    <?php foreach ($knownForms as $fid => $info) : ?>
                        <option value="<?php echo esc_attr((string) $fid); ?>"><?php echo esc_html((string) $info['name']); ?> &nbsp;<small style="color:#666;">(<?php echo esc_html((string) $fid); ?>)</small></option>
                    <?php endforeach; ?>
                </select>
                <p class="description" style="margin-top:4px;"><?php echo esc_html__('Hold ⌘ / Ctrl to select multiple. The global sync-mode setting is bypassed for this run — use this when you want to backfill a specific form without changing live-sync scope.', 'gather-grove-notion-sync'); ?></p>
            <?php endif; ?>
        </div>
        <p>
            <button type="button" class="button button-primary" id="ns-backfill-start"><?php echo esc_html__('Start backfill', 'gather-grove-notion-sync'); ?></button>
            <button type="button" class="button" id="ns-backfill-reset"><?php echo esc_html__('Reset sync record', 'gather-grove-notion-sync'); ?></button>
            <span id="ns-backfill-status" style="margin-left:10px;"></span>
        </p>
        <div id="ns-backfill-progress" style="display:none;">
            <progress id="ns-backfill-bar" value="0" max="100" style="width:100%;height:18px;"></progress>
            <p id="ns-backfill-counts" style="margin:8px 0;"></p>
            <ul id="ns-backfill-errors" style="color:#a00;margin:0;padding-left:20px;"></ul>
        </div>
        <?php
    }
}
