<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Logger;

/**
 * Contact Form 7 → Notion. Captures every accepted submission, whatever
 * happened to its email, maps each form tag to the normalized payload, and
 * pushes through the shared syncer.
 */
final class Cf7Integration extends AbstractIntegration
{
    /** CF7 form-tag basetype → our normalized field type token. */
    private const TYPE_MAP = [
        'email'      => 'email',
        'tel'        => 'tel',
        'url'        => 'url',
        'number'     => 'number',
        'range'      => 'number',
        'date'       => 'date',
        'select'     => 'select',
        'radio'      => 'radio',
        'checkbox'   => 'checkbox',
        'acceptance' => 'acceptance',
        'file'       => 'file',
        'textarea'   => 'textarea',
        'text'       => 'text',
    ];

    /**
     * The `wpcf7_submit` statuses that mean "a real, valid entry". Spam,
     * validation failures, a missing acceptance and a submission another
     * plugin aborted are not entries. Same set Flamingo stores, minus spam.
     */
    private const CAPTURED_STATUSES = ['mail_sent', 'mail_failed'];

    public function id(): string
    {
        return 'cf7';
    }

    public function label(): string
    {
        return 'Contact Form 7';
    }

    public function isAvailable(): bool
    {
        return defined('WPCF7_VERSION') || class_exists('WPCF7_ContactForm');
    }

    public function register(): void
    {
        // 🚨 `wpcf7_submit`, not the mail hooks. This used to listen on
        // `wpcf7_mail_sent` (+ a `wpcf7_skipped_mail` CF7 never fires; a
        // skipped mail step reports mail_sent), so a form whose email FAILED —
        // expired SMTP credentials, a host blocking mail — accepted the
        // visitor's entry and sent nothing to Notion and nothing to the
        // activity log. `wpcf7_submit` fires once per submission with its
        // status, which is also how Flamingo stores entries; one hook means one
        // row, however the mail step went.
        add_action('wpcf7_submit', [$this, 'handleSubmit'], 10, 2);
    }

    /**
     * @param mixed $contactForm WPCF7_ContactForm
     * @param mixed $result      the submission result; `status` is what matters
     */
    public function handleSubmit(mixed $contactForm, mixed $result = []): void
    {
        $status = is_array($result) ? (string) ($result['status'] ?? '') : '';
        if (!in_array($status, self::CAPTURED_STATUSES, true)) {
            return;
        }

        $captured = $this->capture($contactForm);
        if ($captured === null || $status !== 'mail_failed') {
            return;
        }

        [$formId, $formName] = $captured;
        (new Logger())->record([
            'form_id'   => $formId,
            'form_name' => $formName,
            'action'    => 'mail_failed',
            'error'     => 'Contact Form 7 could not send this form\'s email. The entry was still sent to Notion; check the site\'s email sending.',
            'source'    => $this->id(),
        ]);
    }

    /**
     * Push the current submission. Returns [formId, formName], or null when
     * there was nothing to send.
     *
     * @return array{0:string,1:string}|null
     */
    private function capture(mixed $contactForm): ?array
    {
        if (!is_object($contactForm) || !method_exists($contactForm, 'id')) {
            return null;
        }
        if (!class_exists('WPCF7_Submission')) {
            return null;
        }
        $submission = \WPCF7_Submission::get_instance();
        if (!is_object($submission) || !method_exists($submission, 'get_posted_data')) {
            return null;
        }

        $posted = $submission->get_posted_data();
        if (!is_array($posted) || $posted === []) {
            return null;
        }

        $types  = $this->tagTypes($contactForm);
        $fields = [];
        foreach ($posted as $name => $value) {
            $key = (string) $name;
            // CF7 internal/meta fields and recaptcha tokens.
            if ($key === '' || str_starts_with($key, '_wpcf7') || $key === 'g-recaptcha-response') {
                continue;
            }
            $type     = $types[$key] ?? 'text';
            $multiple = is_array($value);
            $fields[] = $this->field($key, $this->humanize($key), $type, $value, $multiple);
        }

        if ($fields === []) {
            return null;
        }

        $formId   = 'cf7-' . (string) $contactForm->id();
        $formName = method_exists($contactForm, 'title') ? (string) $contactForm->title() : $formId;
        $this->push($formId, $formName, $fields);

        return [$formId, $formName];
    }

    /**
     * Map each form-tag name to our normalized type via the tag's basetype.
     *
     * @return array<string,string> field name => type token
     */
    private function tagTypes(object $contactForm): array
    {
        if (!method_exists($contactForm, 'scan_form_tags')) {
            return [];
        }
        $out = [];
        foreach ((array) $contactForm->scan_form_tags() as $tag) {
            $name = is_object($tag) ? (string) ($tag->name ?? '') : (string) ($tag['name'] ?? '');
            $base = is_object($tag) ? (string) ($tag->basetype ?? '') : (string) ($tag['basetype'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[$name] = self::TYPE_MAP[$base] ?? 'text';
        }
        return $out;
    }
}
