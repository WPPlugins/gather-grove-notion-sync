<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Gather Grove Booking → Notion. Subscribes to the ecosystem activity stream
 * (`gather_grove/activity`) for booking-domain kinds and mirrors each event onto
 * the client's Notion row — one row per client (matched on Email), with bookings,
 * attendance, and purchases appended to the page log. Makes Notion a studio CRM.
 *
 * 🚨 Matched on Email ALWAYS, not only when the site-wide dedup switch is on.
 * That switch is off by default, and until 0.52.2 it governed this adapter too,
 * so a studio following "one row per client" got a new row on every booking.
 * The switch still governs ordinary form submissions.
 *
 * Reads only via WordPress core (user email/name) and Booking's documented,
 * read-stable Models (Session/Booking) — never by writing to Booking tables, per
 * the ecosystem abilities-via-services rule.
 *
 * Two feeds, deduped by booking flow so a member is never synced twice:
 *   - Members  → the `gather_grove/activity` stream (booked/attended/cancelled/
 *     purchased), which carries the WP user id.
 *   - Guests   → `gather_grove_booking_payment_confirmed`, the one path that
 *     fires for account-less bookings; we handle ONLY guests there (client_id 0),
 *     reading guest_email/name/phone off the booking row.
 */
final class BookingIntegration extends AbstractIntegration
{
    /**
     * The form id and name every Booking row is written under. Public because
     * EmailChangeSync resolves the same database and Email column to find a
     * member's row again after their email changes.
     */
    public const FORM_ID   = 'booking';
    public const FORM_NAME = 'Gather Grove Booking';

    /** Activity kinds this adapter mirrors → human "Activity" label. */
    private const KIND_LABELS = [
        'session.booked'    => 'Booked',
        'session.attended'  => 'Attended',
        'session.cancelled' => 'Cancelled',
        'product.purchased' => 'Purchased',
    ];

    public function id(): string
    {
        return self::FORM_ID;
    }

    public function label(): string
    {
        return self::FORM_NAME;
    }

    public function isAvailable(): bool
    {
        return class_exists('\\GatherGrove\\Booking\\Services\\ActivityEmitter');
    }

    public function register(): void
    {
        add_action('gather_grove/activity', [$this, 'handle'], 10, 1);
        // Guest bookings only — members come through the activity stream above.
        add_action('gather_grove_booking_payment_confirmed', [$this, 'handleGuestBooking'], 10, 4);
    }

    /**
     * Capture account-less ("guest") bookings, which never reach the activity
     * stream. Members (client_id > 0) are skipped here to avoid double-syncing.
     *
     * @param mixed $bookingId     gg_bookings.id
     * @param mixed $sessionId     gg_sessions.id
     * @param mixed $clientId      gg_clients.id; 0 for a guest
     * @param mixed $paymentStatus unused (status read off the booking row)
     */
    public function handleGuestBooking(mixed $bookingId, mixed $sessionId = 0, mixed $clientId = 0, mixed $paymentStatus = ''): void
    {
        if ((int) $clientId !== 0) {
            return; // member — already mirrored via gather_grove/activity
        }
        if ($this->isDemoSession((int) $sessionId)) {
            return; // sandbox booking — see isDemoActivity()
        }
        $booking = $this->bookingModel('Booking', (int) $bookingId);
        if ($booking === null) {
            return;
        }
        $email = trim((string) ($booking->guest_email ?? ''));
        if ($email === '') {
            return; // no dedup key
        }

        $fields = [
            $this->field('email', 'Email', 'email', $email),
            $this->field('name', 'Name', 'text', trim((string) ($booking->guest_name ?? ''))),
        ];
        $phone = trim((string) ($booking->guest_phone ?? ''));
        if ($phone !== '') {
            $fields[] = $this->field('phone', 'Phone', 'tel', $phone);
        }
        $fields[] = $this->field('activity', 'Activity', 'select', 'Booked');
        $this->appendSessionFields($fields, (int) $sessionId, (int) $bookingId);

        $this->push(self::FORM_ID, self::FORM_NAME, $fields, null, 'email');
    }

    /** @param mixed $activity the gather_grove/activity payload */
    public function handle(mixed $activity): void
    {
        if (!is_array($activity)) {
            return;
        }
        $kind = (string) ($activity['kind'] ?? '');
        if (!isset(self::KIND_LABELS[$kind])) {
            return; // ignore non-booking-domain kinds (Courses/Communities later)
        }

        $memberId = (int) ($activity['member_id'] ?? 0);
        if ($memberId <= 0) {
            return; // guest events carry no member id on the stream — skipped for v1
        }
        $user  = get_userdata($memberId);
        $email = $user ? (string) $user->user_email : '';
        if ($email === '') {
            return; // no dedup key, nothing to merge on
        }

        $subject = is_array($activity['subject'] ?? null) ? $activity['subject'] : [];
        $context = is_array($activity['context'] ?? null) ? $activity['context'] : [];

        if ($this->isDemoActivity($subject)) {
            return;
        }

        $fields = [
            $this->field('email', 'Email', 'email', $email),
            $this->field('name', 'Name', 'text', $user ? (string) $user->display_name : ''),
            $this->field('activity', 'Activity', 'select', self::KIND_LABELS[$kind]),
        ];

        if ((string) ($subject['type'] ?? '') === 'session') {
            $this->appendSessionFields($fields, (int) ($subject['id'] ?? 0), (int) ($context['booking_id'] ?? 0));
        } elseif ((string) ($subject['type'] ?? '') === 'product') {
            $this->appendProductFields($fields, (int) ($subject['id'] ?? 0), $context);
        }

        $occurredAt  = (string) ($activity['occurred_at'] ?? '');
        $submittedAt = $occurredAt !== '' ? (strtotime($occurredAt) ?: time()) : time();
        $this->push(self::FORM_ID, self::FORM_NAME, $fields, $submittedAt, 'email');
    }

    /** @param list<array<string,mixed>> $fields */
    private function appendSessionFields(array &$fields, int $sessionId, int $bookingId): void
    {
        $session = $this->bookingModel('Session', $sessionId);
        if ($session !== null) {
            $classId = (int) ($session->class_id ?? 0);
            $title   = $classId > 0 ? (string) get_the_title($classId) : '';
            if ($title !== '') {
                $fields[] = $this->field('session', 'Session', 'text', $title);
            }
            $start = (string) ($session->start_datetime ?? '');
            if ($start !== '') {
                $fields[] = $this->field('session_date', 'Session Date', 'date', $start);
            }
        }

        $booking = $this->bookingModel('Booking', $bookingId);
        if ($booking !== null) {
            if (isset($booking->amount_paid)) {
                $fields[] = $this->field('amount', 'Amount', 'number', (float) $booking->amount_paid);
            }
            $currency = (string) ($booking->currency ?? '');
            if ($currency !== '') {
                $fields[] = $this->field('currency', 'Currency', 'text', $currency);
            }
            $status = (string) ($booking->status ?? '');
            if ($status !== '') {
                $fields[] = $this->field('status', 'Status', 'select', $status);
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $fields
     * @param array<string,mixed>       $context
     */
    private function appendProductFields(array &$fields, int $productId, array $context): void
    {
        $title = $productId > 0 ? (string) get_the_title($productId) : '';
        if ($title !== '') {
            $fields[] = $this->field('item', 'Item', 'text', $title);
        }
        $amountCents = (int) ($context['amount_cents'] ?? 0);
        if ($amountCents > 0) {
            $fields[] = $this->field('amount', 'Amount', 'number', $amountCents / 100);
        }
        $currency = (string) ($context['currency'] ?? '');
        if ($currency !== '') {
            $fields[] = $this->field('currency', 'Currency', 'text', $currency);
        }
        $type = (string) ($context['product_type'] ?? '');
        if ($type !== '') {
            $fields[] = $this->field('product_type', 'Type', 'select', $type);
        }
    }

    /**
     * Read a Booking model row by id via its documented, read-stable ::find().
     * Guarded so a missing/renamed class can never fatal the activity hook.
     */
    /**
     * Should this activity be withheld from Notion because it belongs to the
     * demo studio rather than the real one?
     *
     * WHY THIS IS NOT an `is_demo` check: on a Demo Mode site the SHOWROOM seed
     * is deliberately stamped `is_demo = 0` so the sandbox behaves like real
     * data (it is permanent, and Purge only clears `is_demo = 1`). On
     * gathergrove.io every one of 4,232 bookings and 849 sessions is
     * `is_demo = 0`, so `DemoMode::is_demo_booking()` answers false for
     * `iris-adeyemi-8@demo.gathergrove.test` exactly as it does for a real
     * client. Filtering on that column would have let the entire fake studio
     * through into a live CRM.
     *
     * `DemoMode::should_stamp_demo()` is Booking's own canonical answer and it
     * handles the case that matters: a real offering flagged live coexisting
     * with the sandbox on one site. Verified on gathergrove.io — the Open Grove
     * Call (a genuine class, flagged live) answers false and syncs, while the
     * eleven showroom classes answer true and are withheld.
     *
     * Fails OPEN: with Booking absent or the predicate unavailable, nothing is
     * withheld, so a site without Demo Mode is unaffected. Override with the
     * `gather_grove_notion_sync_skip_demo` filter to sync the sandbox anyway.
     *
     * @param array<string,mixed> $subject the activity stream's subject
     */
    private function isDemoActivity(array $subject): bool
    {
        $type = (string) ($subject['type'] ?? '');
        $id   = (int) ($subject['id'] ?? 0);

        if ($type === 'session') {
            return $this->isDemoSession($id);
        }
        if ($type === 'product') {
            // A package/membership carries no session; ask about the offering
            // post directly, same live-flag rule.
            return $this->isDemoOffering($id);
        }

        return false;
    }

    private function isDemoSession(int $sessionId): bool
    {
        if ($sessionId <= 0 || !$this->skipDemo()) {
            return false;
        }
        $cls = '\\GatherGrove\\Booking\\Services\\DemoMode';
        if (!class_exists($cls) || !method_exists($cls, 'should_stamp_demo')) {
            return false;
        }

        return (bool) $cls::should_stamp_demo($sessionId);
    }

    private function isDemoOffering(int $postId): bool
    {
        if ($postId <= 0 || !$this->skipDemo()) {
            return false;
        }
        $cls = '\\GatherGrove\\Booking\\Services\\DemoMode';
        if (!class_exists($cls) || !method_exists($cls, 'is_active') || !method_exists($cls, 'is_live_offering')) {
            return false;
        }

        return $cls::is_active() && !$cls::is_live_offering($postId);
    }

    private function skipDemo(): bool
    {
        /**
         * Whether Demo Mode activity is withheld from Notion. Default true —
         * a sandbox client in a real CRM is worse than a missing row.
         *
         * @param bool $skip
         */
        return (bool) apply_filters('gather_grove_notion_sync_skip_demo', true);
    }

    private function bookingModel(string $model, int $id): ?object
    {
        $cls = '\\GatherGrove\\Booking\\Models\\' . $model;
        if ($id <= 0 || !class_exists($cls) || !method_exists($cls, 'find')) {
            return null;
        }
        $row = $cls::find($id);
        return is_object($row) ? $row : null;
    }
}
