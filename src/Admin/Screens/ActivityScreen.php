<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin\Screens;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Admin\AdminContext;
use GatherGrove\NotionSync\Admin\Screen;
use GatherGrove\NotionSync\Admin\Ui;
use GatherGrove\NotionSync\Logger;

/**
 * The Activity tab: what the sync has been doing, and the CSV of it.
 *
 * The narrowest of the screens split out of `Settings` — one collaborator, and
 * every piece of it (the table, the counts, Clear log, Export CSV, the
 * spreadsheet-injection guard) is about the activity log and nothing else.
 *
 * @since 0.48.0
 */
final class ActivityScreen extends Screen
{
    private const EXPORT_ACTION = 'gather_grove_notion_sync_export_log';

    public function __construct(
        AdminContext $ctx,
        private readonly Logger $logger,
    ) {
        parent::__construct($ctx);
    }

    public function register(): void
    {
        add_action('wp_ajax_gather_grove_notion_sync_clear_log', [$this, 'ajaxClearLog']);
        add_action('admin_post_' . self::EXPORT_ACTION, [$this, 'handleExportLog']);
    }

    public function ajaxClearLog(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_log');

        $this->logger->clear();
        wp_send_json_success(['ok' => true]);
    }

    public function handleExportLog(): void
    {
        $this->requireAdmin();
        check_admin_referer(self::EXPORT_ACTION);

        $rows = $this->logger->recent(1000);

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="notion-sync-log-' . gmdate('Ymd-His') . '.csv"');

        $out = fopen('php://output', 'w');
        if ($out === false) {
            exit;
        }
        fputcsv($out, [
            __('Created (UTC)', 'gather-grove-notion-sync'),
            __('Source', 'gather-grove-notion-sync'),
            __('Form ID', 'gather-grove-notion-sync'),
            __('Form Name', 'gather-grove-notion-sync'),
            __('Submission ID', 'gather-grove-notion-sync'),
            __('Action', 'gather-grove-notion-sync'),
            __('Notion Page ID', 'gather-grove-notion-sync'),
            __('Error', 'gather-grove-notion-sync'),
        ]);
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'csvSafe'], [
                (string) ($row->created_at ?? ''),
                (string) ($row->source ?? ''),
                (string) ($row->form_id ?? ''),
                (string) ($row->form_name ?? ''),
                (string) ($row->submission_id ?? ''),
                (string) ($row->action ?? ''),
                (string) ($row->notion_page_id ?? ''),
                (string) ($row->error ?? ''),
            ]));
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- this is the php://output stream for a CSV download, not a file on disk; WP_Filesystem has no equivalent.
        fclose($out);
        exit;
    }

    /**
     * Neutralise spreadsheet formula injection. form_name and error carry
     * submitter-controlled text (dedup values, Notion's validation echoes), and
     * a cell starting with =, +, -, @ or a tab/CR executes when the export is
     * opened in Excel or Sheets. A leading apostrophe makes it literal text.
     */
    public static function csvSafe(string $cell): string
    {
        if ($cell !== '' && strpbrk($cell[0], "=+-@\t\r") !== false) {
            return "'" . $cell;
        }
        return $cell;
    }

    public function render(): void
    {
        ?>
        <?php Ui::cardOpen(__('Recent activity', 'gather-grove-notion-sync')); ?>
            <?php $this->renderActivitySection(); ?>
        <?php Ui::cardClose(); ?>
        <?php
    }

    private function renderActivitySection(): void
    {
        $rows   = $this->logger->recent(50);
        $counts = $this->logger->actionCounts();
        $total  = $this->logger->count();
        ?>
        <p class="gg-card__help"><?php printf(
            /* translators: %s: number of log entries shown. */
            esc_html(_n('Last %s entry. Table is capped at 1000 rows; older entries auto-prune.', 'Last %s entries. Table is capped at 1000 rows; older entries auto-prune.', count($rows), 'gather-grove-notion-sync')),
            esc_html(number_format_i18n(count($rows)))
        ); ?></p>
        <div class="gg-notion-sync-meta">
            <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Created:', 'gather-grove-notion-sync'); ?> <strong><?php echo esc_html(number_format_i18n((int) ($counts['created'] ?? 0))); ?></strong></span>
            <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Updated:', 'gather-grove-notion-sync'); ?> <strong><?php echo esc_html(number_format_i18n((int) ($counts['updated'] ?? 0))); ?></strong></span>
            <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Failed:', 'gather-grove-notion-sync'); ?> <strong><?php echo esc_html(number_format_i18n((int) ($counts['failed'] ?? 0))); ?></strong></span>
        </div>
        <?php // ⚠ A div, not a p. A <form> is not valid inside <p>, so the
              // browser closed the paragraph before it and the Export button
              // landed on its own line — which is what it had been doing. ?>
        <div class="gg-notion-sync-actions">
            <button type="button" class="button" id="ns-log-clear"><?php echo esc_html__('Clear log', 'gather-grove-notion-sync'); ?></button>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr(self::EXPORT_ACTION); ?>" />
                <?php wp_nonce_field(self::EXPORT_ACTION); ?>
                <button type="submit" class="button"><?php echo esc_html__('Export CSV', 'gather-grove-notion-sync'); ?></button>
            </form>
            <span id="ns-log-status" aria-live="polite"></span>
        </div>
        <?php if ($rows === []) : ?>
            <?php Ui::emptyState(
                __('No activity yet', 'gather-grove-notion-sync'),
                __('Every sync this plugin makes is recorded here — what was created, what was updated, and anything that failed. Submit a form to see the first entry.', 'gather-grove-notion-sync')
            ); ?>
        <?php else : ?>
        <?php Ui::tableOpen(
            [
                __('When', 'gather-grove-notion-sync'),
                __('Source', 'gather-grove-notion-sync'),
                __('Form', 'gather-grove-notion-sync'),
                __('Result', 'gather-grove-notion-sync'),
                __('Details', 'gather-grove-notion-sync'),
            ],
            ['140px', '80px', '', '90px', '']
        ); ?>
                <?php foreach ($rows as $row) :
                    $createdTs = strtotime((string) $row->created_at);
                    $when = $createdTs
                        ? sprintf(
                            /* translators: %s: human-readable time difference, e.g. "20 minutes". */
                            __('%s ago', 'gather-grove-notion-sync'),
                            human_time_diff($createdTs)
                        )
                        : (string) $row->created_at;
                    $action = (string) $row->action;
                ?>
                    <tr>
                        <td><?php echo esc_html($when); ?></td>
                        <td><?php echo esc_html((string) $row->source); ?></td>
                        <td>
                            <strong><?php echo esc_html((string) $row->form_name); ?></strong>
                            <?php if ($row->form_id !== '') : ?>
                                <br /><code><?php echo esc_html((string) $row->form_id); ?></code>
                            <?php endif; ?>
                        </td>
                        <td><?php Ui::badge($this->actionLabel($action), Ui::actionVariant($action)); ?></td>
                        <td>
                            <?php if ($action === 'failed' && !empty($row->error)) : ?>
                                <code style="color:#a00;"><?php echo esc_html((string) $row->error); ?></code>
                            <?php elseif (in_array($action, ['dedup_conflict', 'mail_failed'], true) && !empty($row->error)) : ?>
                                <code style="color:#b8860b;"><?php echo esc_html((string) $row->error); ?></code>
                            <?php elseif (!empty($row->notion_page_id)) :
                                $pid = str_replace('-', '', (string) $row->notion_page_id);
                            ?>
                                <a href="https://www.notion.so/<?php echo esc_attr($pid); ?>" target="_blank" rel="noopener"><?php echo esc_html__('View in Notion ↗', 'gather-grove-notion-sync'); ?></a>
                            <?php endif; ?>
                            <?php if (!empty($row->submission_id)) : ?>
                                <span class="description"><?php printf(
                                    /* translators: %s: the Elementor submission ID. */
                                    esc_html__('submission #%s', 'gather-grove-notion-sync'),
                                    esc_html(number_format_i18n((int) $row->submission_id))
                                ); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php Ui::tableClose(); ?>
        <?php endif; ?>
        <?php
    }
}
