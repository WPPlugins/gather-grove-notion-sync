<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Admin\Screens;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Admin\AdminContext;
use GatherGrove\NotionSync\Admin\Screen;
use GatherGrove\NotionSync\Admin\Ui;
use GatherGrove\NotionSync\DatabaseRouter;
use GatherGrove\NotionSync\FormDefinitionResolver;
use GatherGrove\NotionSync\FormInspector;
use GatherGrove\NotionSync\NotionClient;
use GatherGrove\NotionSync\Plugin;
use GatherGrove\NotionSync\Settings;

/**
 * The Forms tab: which forms have been seen, and how each field maps to Notion.
 *
 * ⚠ `sanitizeFormFieldOverrides()` is a `register_setting` callback, and
 * `registerSettings()` deliberately stays on `Settings` — one place registers
 * the option group. `Settings` passes `[$this->formsScreen,
 * 'sanitizeFormFieldOverrides']` as the callback, the same "expose what the
 * owner needs" move `SourcesScreen::ajaxActions()` already makes.
 *
 * @since 0.48.0
 */
final class FormsScreen extends Screen
{
    private const RESCAN_ACTION = 'gather_grove_notion_sync_rescan_forms';

    public function __construct(
        AdminContext $ctx,
        private readonly FormInspector $formInspector,
        private readonly FormDefinitionResolver $formDefinitions,
        private readonly DatabaseRouter $databaseRouter,
        private readonly NotionClient $client,
    ) {
        parent::__construct($ctx);
    }

    public function register(): void
    {
        add_action('admin_post_' . self::RESCAN_ACTION, [$this, 'handleRescanForms']);
        add_action('wp_ajax_gather_grove_notion_sync_create_form_database', [$this, 'ajaxCreateFormDatabase']);
    }

    public function handleRescanForms(): void
    {
        $this->requireAdmin();
        check_admin_referer(self::RESCAN_ACTION);

        $this->formDefinitions->clearCache();
        $fresh = $this->formDefinitions->getAllFormDefinitions(true);

        $args = [
            'page'            => $this->ctx->pageSlug,
            'tab'             => 'forms',
            'gather_grove_notion_sync_msg' => 'rescan_ok',
            'found'           => count($fresh),
        ];
        $formId = isset($_REQUEST['form']) ? sanitize_text_field((string) wp_unslash($_REQUEST['form'])) : '';
        if ($formId !== '') {
            $args['form'] = $formId;
        }
        wp_safe_redirect(add_query_arg($args, $this->ctx->baseUrl()));
        exit;
    }


    public function ajaxCreateFormDatabase(): void
    {
        $this->requireAjaxAdmin();
        check_ajax_referer('gather_grove_notion_sync_create_db');

        $parentId = isset($_POST['parent_id']) ? sanitize_text_field((string) wp_unslash($_POST['parent_id'])) : '';
        $formId   = isset($_POST['form_id']) ? sanitize_text_field((string) wp_unslash($_POST['form_id'])) : '';
        $title    = isset($_POST['title']) ? sanitize_text_field((string) wp_unslash($_POST['title'])) : '';

        if ($parentId === '') {
            wp_send_json_error('Pick a parent page first.');
        }
        if ($formId === '') {
            wp_send_json_error('Missing form ID.');
        }
        if ($title === '') {
            $title = $formId;
        }

        $existing = $this->databaseRouter->overrides();
        if (isset($existing[$formId]) && $existing[$formId] !== '') {
            wp_send_json_error('That form already has a database override. Clear it first if you want a new database.');
        }

        $newDbId = $this->client->createDatabase($parentId, $title);
        if ($newDbId === null) {
            wp_send_json_error($this->client->getLastError() ?? 'Database creation failed.');
        }

        $existing[$formId] = $newDbId;
        update_option(Plugin::OPTION_FORM_DATABASE_OVERRIDES, $existing, false);

        wp_send_json_success([
            'database_id' => $newDbId,
            'form_id'     => $formId,
            'title'       => $title,
        ]);
    }


    public function sanitizeFormFieldOverrides(mixed $value): array
    {
        $existing = get_option(Plugin::OPTION_FORM_FIELD_OVERRIDES, []);
        $clean    = is_array($existing) ? $existing : [];

        if (!is_array($value)) {
            return $clean;
        }

        foreach ($value as $formId => $fields) {
            $formId = sanitize_text_field((string) $formId);
            if ($formId === '' || !is_array($fields)) {
                continue;
            }

            $perField = [];
            foreach ($fields as $fieldId => $entry) {
                $fieldId = sanitize_text_field((string) $fieldId);
                if ($fieldId === '' || !is_array($entry)) {
                    continue;
                }

                $row = [];

                $columnName = isset($entry['column_name']) ? trim((string) $entry['column_name']) : '';
                if ($columnName !== '') {
                    $row['column_name'] = sanitize_text_field($columnName);
                }

                $columnType = isset($entry['column_type']) ? trim((string) $entry['column_type']) : '';
                if ($columnType !== '' && array_key_exists($columnType, Plugin::OVERRIDABLE_NOTION_TYPES)) {
                    $row['column_type'] = $columnType;
                }

                $scope = isset($entry['scope']) ? trim((string) $entry['scope']) : '';
                if ($scope !== '' && array_key_exists($scope, Plugin::OVERRIDABLE_FIELD_SCOPES)) {
                    $row['scope'] = $scope;
                }

                if ($row !== []) {
                    $perField[$fieldId] = $row;
                }
            }

            if ($perField === []) {
                unset($clean[$formId]);
            } else {
                $clean[$formId] = $perField;
            }
        }

        return $clean;
    }

    /**
     * @return array<string, array<string,string>>
     */


    public function render(): void
    {
        $forms = $this->formInspector->forms();

        if ($forms === []) {
            ?>
            <?php Ui::cardOpen(__('Per-form field mapping', 'gather-grove-notion-sync')); ?>
                <?php Ui::emptyState(
                    __('No forms detected yet', 'gather-grove-notion-sync'),
                    __('This tab shows how each form\'s fields map into Notion. Submit any Elementor form on this site — or run a schema refresh after defining one — and it will appear here.', 'gather-grove-notion-sync')
                ); ?>
                <?php $this->renderRescanFormsButton(''); ?>
            <?php Ui::cardClose(); ?>
            <?php
            return;
        }

        // Read-only routing: `form` only selects which form's mapping renders.
        $selectedId = isset($_GET['form']) ? sanitize_text_field((string) wp_unslash($_GET['form'])) : '';
        $valid      = array_column($forms, 'id');
        if ($selectedId === '' || !in_array($selectedId, $valid, true)) {
            $selectedId = $forms[0]['id'];
        }
        ?>
        <?php Ui::cardOpen(__('Per-form field mapping', 'gather-grove-notion-sync')); ?>
            <p class="gg-card__help"><?php $this->helpLink(sprintf(
                /* translators: %s: link to the General tab, already wrapped in an anchor. */
                __('Configure how each field on this form maps into Notion. Leave any cell blank or set to <em>default</em> to fall through to the standard behaviour (shared-fields rule + rename map). Per-form overrides win over the global Shared Fields list under %s.', 'gather-grove-notion-sync'),
                '<a href="' . esc_url($this->tabUrl('general')) . '">' . esc_html__('Setup', 'gather-grove-notion-sync') . '</a>'
            )); ?></p>
            <?php $this->renderRescanFormsButton($selectedId); ?>
            <div class="gg-notion-sync-forms-layout">
                <aside class="gg-notion-sync-forms-sidebar">
                    <ol class="gg-notion-sync-forms-list">
                        <?php foreach ($forms as $form) :
                            $isActive = $form['id'] === $selectedId;
                            $url      = add_query_arg(['page' => $this->ctx->pageSlug, 'tab' => 'forms', 'form' => $form['id']], $this->ctx->baseUrl());
                        ?>
                            <li>
                                <a href="<?php echo esc_url($url); ?>" class="gg-notion-sync-forms-item<?php echo $isActive ? ' is-active' : ''; ?>">
                                    <strong class="gg-notion-sync-forms-item__name"><?php echo esc_html($form['name']); ?></strong>
                                    <span class="gg-notion-sync-forms-item__meta">
                                        <span class="gg-notion-sync-mono"><?php echo esc_html($form['id']); ?></span>
                                        <?php if ($form['field_count'] > 0) : ?>
                                            · <?php printf(
                                                /* translators: %s: number of fields on the form. */
                                                esc_html(_n('%s field', '%s fields', (int) $form['field_count'], 'gather-grove-notion-sync')),
                                                esc_html(number_format_i18n((int) $form['field_count']))
                                            ); ?>
                                        <?php endif; ?>
                                    </span>
                                    <?php if ($form['last_seen'] > 0) : ?>
                                        <span class="gg-notion-sync-forms-item__seen"><?php printf(
                                            /* translators: %s: human-readable time difference, e.g. "2 hours". */
                                            esc_html__('%s ago', 'gather-grove-notion-sync'),
                                            esc_html(human_time_diff($form['last_seen']))
                                        ); ?></span>
                                    <?php endif; ?>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </aside>
                <section class="gg-notion-sync-forms-detail">
                    <?php $this->renderFormDetail($selectedId, $forms); ?>
                </section>
            </div>
        <?php Ui::cardClose(); ?>
        <?php
    }


    private function renderRescanFormsButton(string $selectedFormId): void
    {
        $actionUrl = admin_url('admin-post.php');
        ?>
        <form method="post" action="<?php echo esc_url($actionUrl); ?>" class="gg-notion-sync-forms-rescan">
            <?php wp_nonce_field(self::RESCAN_ACTION); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::RESCAN_ACTION); ?>" />
            <?php if ($selectedFormId !== '') : ?>
                <input type="hidden" name="form" value="<?php echo esc_attr($selectedFormId); ?>" />
            <?php endif; ?>
            <button type="submit" class="button"><?php echo esc_html__('Rescan forms', 'gather-grove-notion-sync'); ?></button>
            <span class="description"><?php $this->help(__('Clears the 10-minute Elementor form-definitions cache and rescans <code>_elementor_data</code> immediately. Snapshots captured from live submissions are also re-applied as fallbacks.', 'gather-grove-notion-sync')); ?></span>
        </form>
        <?php
    }

    /**
     * @param list<array<string,mixed>> $forms
     */


    private function renderFormDetail(string $formId, array $forms): void
    {
        $meta = null;
        foreach ($forms as $f) {
            if ($f['id'] === $formId) {
                $meta = $f;
                break;
            }
        }
        if ($meta === null) {
            return;
        }
        $fields = $this->formInspector->fields($formId);
        ?>
        <h3 class="gg-notion-sync-forms-detail__title"><?php echo esc_html((string) $meta['name']); ?></h3>
        <div class="gg-notion-sync-meta">
            <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Form ID:', 'gather-grove-notion-sync'); ?> <strong class="gg-notion-sync-mono"><?php echo esc_html((string) $meta['id']); ?></strong></span>
            <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Database:', 'gather-grove-notion-sync'); ?> <strong><?php
                echo $meta['database_id'] !== ''
                    ? esc_html((string) $meta['database_short'])
                    : '<em>' . esc_html__('none configured', 'gather-grove-notion-sync') . '</em>';
            ?></strong></span>
            <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Scope:', 'gather-grove-notion-sync'); ?> <strong><?php
                echo $meta['in_scope']
                    ? esc_html__('Active', 'gather-grove-notion-sync')
                    : esc_html__('Not synced', 'gather-grove-notion-sync');
            ?></strong></span>
            <?php if ((int) $meta['last_seen'] > 0) : ?>
                <span class="gg-notion-sync-meta__item"><?php echo esc_html__('Last submission:', 'gather-grove-notion-sync'); ?> <strong><?php printf(
                    /* translators: %s: human-readable time difference, e.g. "2 hours". */
                    esc_html__('%s ago', 'gather-grove-notion-sync'),
                    esc_html(human_time_diff((int) $meta['last_seen']))
                ); ?></strong></span>
            <?php endif; ?>
        </div>

        <?php if ($fields === []) : ?>
            <?php Ui::emptyState(
                __('No fields found for this form', 'gather-grove-notion-sync'),
                __('Try <strong>Rescan forms</strong> above — it clears the cache and rewalks Elementor\'s stored data. If the form lives in a popup, a global widget, or a theme-builder template the walker cannot reach, submit it once: a live submission records its field structure as a fallback.', 'gather-grove-notion-sync'),
                '',
                true
            ); ?>
            <?php
            return;
        endif;
        ?>

        <?php
        $dedupBreakers = $this->formInspector->dedupKeyBreakers($formId);
        if ($dedupBreakers !== []) :
            $dedupKey = trim((string) get_option(Plugin::OPTION_DEDUP_KEY, Plugin::DEFAULT_DEDUP_KEY));
            $breakerLabels = [];
            foreach ($fields as $f) {
                if (in_array($f['id'], $dedupBreakers, true)) {
                    $breakerLabels[] = (string) $f['label'];
                }
            }
        ?>
        <?php
        // Built as one sentence with placeholders rather than assembled around a
        // loop: the old markup grew its own plural ("override" + "s") and glued
        // the field list together mid-sentence, neither of which survives
        // translation. The list is joined first, then dropped into a whole
        // translated sentence chosen by _n().
        $breakerList = implode(
            _x(', ', 'separator between field names in a list', 'gather-grove-notion-sync'),
            array_map(
                static fn(string $label): string => '<code>' . esc_html($label) . '</code>',
                $breakerLabels
            )
        );
        ?>
        <?php Ui::banner('', 'warning', __('Dedup misalignment', 'gather-grove-notion-sync'), $this->helpLinkMarkup(sprintf(
                /* translators: 1: the dedup column name, wrapped in <code>. 2: list of overridden field names, each wrapped in <code>. 3: link to the General tab's Deduplication section, already wrapped in an anchor. */
                _n(
                    'Dedup is enabled and matching on %1$s, but your override on %2$s would write to a different column on submissions from this form. Dedup won\'t match across forms for this person. Either clear the override below, or change the dedup-key under %3$s.',
                    'Dedup is enabled and matching on %1$s, but your overrides on %2$s would write to a different column on submissions from this form. Dedup won\'t match across forms for this person. Either clear the overrides below, or change the dedup-key under %3$s.',
                    count($dedupBreakers),
                    'gather-grove-notion-sync'
                ),
                '<code>' . esc_html($dedupKey) . '</code>',
                $breakerList,
                '<a href="' . esc_url($this->tabUrl('general')) . '">' . esc_html__('Setup → Deduplication', 'gather-grove-notion-sync') . '</a>'
        ))); ?>
        <?php endif; ?>

        <form method="post" action="options.php" class="gg-notion-sync-forms-edit">
            <?php settings_fields(Settings::OPTION_GROUP); ?>
            <?php Ui::tableOpen([
                __('Field', 'gather-grove-notion-sync'),
                __('Elementor type', 'gather-grove-notion-sync'),
                __('Column name (empty = default)', 'gather-grove-notion-sync'),
                __('Notion type', 'gather-grove-notion-sync'),
                __('Scope', 'gather-grove-notion-sync'),
            ]); ?>
                    <?php foreach ($fields as $f) :
                        $override   = is_array($f['override']) ? $f['override'] : [];
                        $rowClasses = ['gg-notion-sync-forms-fields__row'];
                        if (!empty($f['has_override'])) {
                            $rowClasses[] = 'has-override';
                        }
                        if (($override['scope'] ?? null) === Plugin::FIELD_SCOPE_SKIP) {
                            $rowClasses[] = 'is-skipped';
                        }
                        $nameInput  = sprintf('%s[%s][%s][column_name]', Plugin::OPTION_FORM_FIELD_OVERRIDES, $formId, $f['id']);
                        $typeInput  = sprintf('%s[%s][%s][column_type]', Plugin::OPTION_FORM_FIELD_OVERRIDES, $formId, $f['id']);
                        $scopeInput = sprintf('%s[%s][%s][scope]',       Plugin::OPTION_FORM_FIELD_OVERRIDES, $formId, $f['id']);
                        $schemaType = $f['notion_type_in_schema'];
                        $defaultName = $f['scope'] === 'skip' ? '' : (string) $f['computed_name'];
                    ?>
                        <tr class="<?php echo esc_attr(implode(' ', $rowClasses)); ?>">
                            <td>
                                <strong><?php echo esc_html((string) $f['label']); ?></strong>
                                <br /><span class="gg-notion-sync-mono"><?php echo esc_html((string) $f['id']); ?></span>
                            </td>
                            <td><span class="gg-notion-sync-mono"><?php echo esc_html((string) $f['elementor_type']); ?></span></td>
                            <td>
                                <input type="text"
                                       name="<?php echo esc_attr($nameInput); ?>"
                                       value="<?php echo esc_attr((string) ($override['column_name'] ?? '')); ?>"
                                       placeholder="<?php echo esc_attr($defaultName); ?>"
                                       class="regular-text gg-notion-sync-forms-fields__name" />
                                <?php if ($f['renamed'] && empty($override['column_name'])) : ?>
                                    <br /><span class="description"><?php $this->help(sprintf(
                                        /* translators: %s: the original column name, wrapped in <code>. */
                                        __('default renamed from %s', 'gather-grove-notion-sync'),
                                        '<code>' . esc_html((string) $f['rename_from']) . '</code>'
                                    )); ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php $hasTypeDrift = $schemaType !== null && $schemaType !== $f['notion_type_plugin']; ?>
                                <select name="<?php echo esc_attr($typeInput); ?>" class="gg-notion-sync-forms-fields__type">
                                    <option value=""><?php printf(
                                        /* translators: %s: the Notion column type the plugin would pick by default. */
                                        esc_html__('— default (%s) —', 'gather-grove-notion-sync'),
                                        esc_html((string) $f['notion_type_plugin'])
                                    ); ?></option>
                                    <?php foreach (Plugin::notionTypeLabels() as $typeSlug => $typeLabel) : ?>
                                        <option value="<?php echo esc_attr($typeSlug); ?>" <?php selected(($override['column_type'] ?? ''), $typeSlug); ?>><?php echo esc_html($typeLabel); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if ($hasTypeDrift) : ?>
                                    <span class="gg-notion-sync-forms-fields__warning" title="<?php echo esc_attr__('Notion\'s API can\'t convert column types. Existing column type does not match what this field would create.', 'gather-grove-notion-sync'); ?>"><?php Ui::badge(__('type drift', 'gather-grove-notion-sync'), 'warning'); ?></span>
                                    <br /><span class="description"><?php $this->helpLink(sprintf(
                                        /* translators: 1: the existing Notion column type, wrapped in <code>. 2: link to the Tools tab, already wrapped in an anchor. */
                                        __('existing in Notion: %1$s — delete this column in Notion (or convert it manually) then %2$s.', 'gather-grove-notion-sync'),
                                        '<code>' . esc_html($schemaType) . '</code>',
                                        '<a href="' . esc_url($this->tabUrl('tools')) . '">' . esc_html__('refresh schema', 'gather-grove-notion-sync') . '</a>'
                                    )); ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <select name="<?php echo esc_attr($scopeInput); ?>" class="gg-notion-sync-forms-fields__scope">
                                    <option value=""><?php echo esc_html__('— default —', 'gather-grove-notion-sync'); ?></option>
                                    <?php foreach (Plugin::fieldScopeLabels() as $scopeSlug => $scopeLabel) : ?>
                                        <option value="<?php echo esc_attr($scopeSlug); ?>" <?php selected(($override['scope'] ?? ''), $scopeSlug); ?>><?php echo esc_html($scopeLabel); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php Ui::tableClose(); ?>
            <p class="gg-notion-sync-forms-edit__notice description">
                <?php $this->help(__('Overrides take effect on the next submission. Notion\'s API can\'t convert an existing column\'s type — if you change the Notion type for a field whose column already exists, delete that column in Notion first (or convert it manually), then click <strong>Tools → Test connection &amp; refresh schema</strong>.', 'gather-grove-notion-sync')); ?>
            </p>
            <?php submit_button(__('Save field overrides for this form', 'gather-grove-notion-sync')); ?>
        </form>
        <?php
    }
}
