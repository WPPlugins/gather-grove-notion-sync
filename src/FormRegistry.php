<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

final class FormRegistry
{
    /**
     * How many forms the registry remembers, newest-seen first.
     *
     * The registry exists to fill a picker on the Forms tab, so a few hundred
     * is already more than anyone reads. The cap is here because the ids need
     * not come from this site's own forms: a caller holding the webhook secret
     * (or any `Api::record()` caller) chooses `formId` freely, and without a
     * limit each new one appends a row to a single option row forever. Trimming
     * the least-recently-seen keeps the forms someone actually uses.
     */
    private const MAX_FORMS = 500;

    /** Longest form id and name kept, so one caller can't store prose here. */
    private const MAX_LENGTH = 200;

    public function record(string $formId, string $formName): void
    {
        if ($formId === '') {
            return;
        }
        $formId = self::clamp($formId);
        $known  = (array) get_option(Plugin::OPTION_KNOWN_FORMS, []);

        $known[$formId] = [
            'name'      => self::clamp($formName !== '' ? $formName : $formId),
            'last_seen' => time(),
        ];

        if (count($known) > self::MAX_FORMS) {
            // Newest-seen wins. uasort is stable in PHP 8, so ids seen in the
            // same second keep insertion order rather than shuffling.
            uasort($known, static fn(array $a, array $b): int => (int) $b['last_seen'] <=> (int) $a['last_seen']);
            $known = array_slice($known, 0, self::MAX_FORMS, true);
        }

        update_option(Plugin::OPTION_KNOWN_FORMS, $known, false);
    }

    private static function clamp(string $value): string
    {
        return function_exists('mb_substr')
            ? mb_substr($value, 0, self::MAX_LENGTH)
            : substr($value, 0, self::MAX_LENGTH);
    }

    /**
     * @return array<string, array{name:string, last_seen:int}>
     */
    public function all(): array
    {
        $known = (array) get_option(Plugin::OPTION_KNOWN_FORMS, []);
        uasort($known, static fn(array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));
        return $known;
    }

    /**
     * Discovered forms plus any IDs typed into the manual list that have never submitted.
     *
     * `all()` only ever contains forms that have submitted at least once, so a form the
     * user has pre-registered by hand would otherwise have no row in the admin — and
     * therefore nowhere to set a per-form database override. Manual-only entries are
     * flagged `pending` so the UI can say so instead of printing a bogus "last seen".
     *
     * @return array<string, array{name:string, last_seen:int, pending:bool}>
     */
    public function allIncludingManual(): array
    {
        $out = [];
        foreach ($this->all() as $formId => $info) {
            $out[(string) $formId] = [
                'name'      => (string) ($info['name'] ?? $formId),
                'last_seen' => (int) ($info['last_seen'] ?? 0),
                'pending'   => false,
            ];
        }

        foreach (self::parseManualIds((string) get_option(Plugin::OPTION_MANUAL_FORM_IDS, '')) as $formId) {
            if (!isset($out[$formId])) {
                $out[$formId] = ['name' => $formId, 'last_seen' => 0, 'pending' => true];
            }
        }

        uasort($out, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        return $out;
    }

    public function isInScope(string $formId): bool
    {
        $mode = (string) get_option(Plugin::OPTION_FORM_MODE, Plugin::FORM_MODE_ALL);
        if ($mode === Plugin::FORM_MODE_ALL) {
            return true;
        }
        if ($formId === '') {
            return false;
        }

        $selected = (array) get_option(Plugin::OPTION_SELECTED_FORMS, []);
        if (in_array($formId, $selected, true)) {
            return true;
        }

        $manual = self::parseManualIds((string) get_option(Plugin::OPTION_MANUAL_FORM_IDS, ''));
        return in_array($formId, $manual, true);
    }

    /**
     * @return list<string>
     */
    public static function parseManualIds(string $raw): array
    {
        $lines = preg_split('/\R+/', $raw) ?: [];
        $ids = [];
        foreach ($lines as $line) {
            $id = trim($line);
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }
}
