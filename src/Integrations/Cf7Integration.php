<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Contact Form 7 → Notion. Fires on a successful submission, maps each form
 * tag to the normalized payload, and pushes through the shared syncer.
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
        // 🚨 Both hooks, because a valid submission does not always send mail.
        //
        // `wpcf7_mail_sent` was the only one, and the docblock claimed it
        // covered "mail sent / skipped-but-valid". It does not: CF7 fires
        // `wpcf7_skipped_mail` when the mail step is turned off (a common
        // setup — the form stores to Flamingo and syncs onward, which is
        // exactly this plugin's case), and neither that nor an SMTP failure
        // fires `wpcf7_mail_sent`. So a site whose mail credentials expired
        // kept accepting submissions while nothing reached Notion and nothing
        // reached the activity log either — the handler returns before any
        // logging, so there was no trace to find.
        //
        // Both hooks pass the same WPCF7_ContactForm and a submission cannot
        // fire both, so handle() needs no guard against a double.
        add_action('wpcf7_mail_sent', [$this, 'handle'], 10, 1);
        add_action('wpcf7_skipped_mail', [$this, 'handle'], 10, 1);
    }

    public function handle(mixed $contactForm): void
    {
        if (!is_object($contactForm) || !method_exists($contactForm, 'id')) {
            return;
        }
        if (!class_exists('WPCF7_Submission')) {
            return;
        }
        $submission = \WPCF7_Submission::get_instance();
        if (!is_object($submission) || !method_exists($submission, 'get_posted_data')) {
            return;
        }

        $posted = $submission->get_posted_data();
        if (!is_array($posted) || $posted === []) {
            return;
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
            return;
        }

        $formId   = 'cf7-' . (string) $contactForm->id();
        $formName = method_exists($contactForm, 'title') ? (string) $contactForm->title() : $formId;
        $this->push($formId, $formName, $fields);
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
