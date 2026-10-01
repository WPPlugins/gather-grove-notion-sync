<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Plugin;

/**
 * WooCommerce orders → Notion. One logical "form" (WooCommerce Orders) so all
 * orders share a column set; the customer Email field lets dedup merge a
 * customer's orders into one row with a per-order log appended to the page body.
 *
 * An order is written at checkout and again whenever its status changes
 * (completed, refunded, cancelled…), onto the SAME row: matched on the order
 * number while site-wide dedup is off, or on the dedup column (the customer's
 * row) while it is on.
 */
final class WooCommerceIntegration extends AbstractIntegration
{
    /**
     * Statuses that belong to the checkout itself rather than to the order's
     * life afterwards. The block checkout keeps an order as `checkout-draft`
     * until it is placed; its status changes before then are not news.
     */
    private const IGNORED_STATUSES = ['checkout-draft'];

    public function id(): string
    {
        return 'woocommerce';
    }

    public function label(): string
    {
        return 'WooCommerce';
    }

    public function isAvailable(): bool
    {
        return class_exists('WooCommerce');
    }

    public function register(): void
    {
        // Classic checkout + Store API (Blocks) checkout. One of the two fires
        // per order depending on the checkout type.
        add_action('woocommerce_checkout_order_processed', [$this, 'handle'], 20, 1);
        add_action('woocommerce_store_api_checkout_order_processed', [$this, 'handle'], 20, 1);
        // Everything after checkout: until 0.52.2 an order reached Notion once,
        // at checkout, and a later refund or completion never did.
        add_action('woocommerce_order_status_changed', [$this, 'handleStatusChange'], 20, 4);
    }

    /** @param mixed $orderOrId order id (classic) or WC_Order (store API) */
    public function handle(mixed $orderOrId): void
    {
        $order = $this->resolveOrder($orderOrId);
        if ($order === null) {
            return;
        }

        $created   = method_exists($order, 'get_date_created') ? $order->get_date_created() : null;
        $createdTs = is_object($created) && method_exists($created, 'getTimestamp') ? $created->getTimestamp() : time();

        $this->pushOrder($order, $createdTs);
    }

    /**
     * @param mixed $orderId
     * @param mixed $from  the old status, without `wc-`
     * @param mixed $to    the new status, without `wc-`
     * @param mixed $order WC_Order, passed by WooCommerce 3.0+
     */
    public function handleStatusChange(mixed $orderId, mixed $from = '', mixed $to = '', mixed $order = null): void
    {
        if (in_array((string) $from, self::IGNORED_STATUSES, true) || in_array((string) $to, self::IGNORED_STATUSES, true)) {
            return;
        }

        $order = $this->resolveOrder(is_object($order) ? $order : $orderId);
        if ($order === null) {
            return;
        }

        // Submitted At is when this change happened; the order's own date stays
        // in the Order Date column and in First Submitted.
        $this->pushOrder($order, time());
    }

    private function resolveOrder(mixed $orderOrId): ?object
    {
        if (is_object($orderOrId)) {
            $order = $orderOrId;
        } elseif (function_exists('wc_get_order')) {
            $order = wc_get_order($orderOrId);
        } else {
            return null;
        }

        return is_object($order) && method_exists($order, 'get_billing_email') ? $order : null;
    }

    private function pushOrder(object $order, int $submittedAt): void
    {
        $email = (string) $order->get_billing_email();
        $name  = trim((string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name());

        $created   = method_exists($order, 'get_date_created') ? $order->get_date_created() : null;
        $createdTs = is_object($created) && method_exists($created, 'getTimestamp') ? $created->getTimestamp() : $submittedAt;

        $fields = [
            $this->field('email', 'Email', 'email', $email),
            $this->field('name', 'Name', 'text', $name),
            $this->field('phone', 'Phone', 'tel', (string) $order->get_billing_phone()),
            $this->field('order_number', 'Order Number', 'text', (string) $order->get_order_number()),
            $this->field('order_total', 'Order Total', 'number', (string) $order->get_total()),
            $this->field('order_currency', 'Currency', 'text', (string) $order->get_currency()),
            $this->field('order_status', 'Order Status', 'select', (string) $order->get_status()),
            $this->field('order_items', 'Items', 'textarea', $this->items($order)),
            $this->field('order_date', 'Order Date', 'date', gmdate('Y-m-d', $createdTs)),
        ];

        // 🔑 The order's identity. With site dedup off (the default) each
        // order is its own row, so a status change finds that row by its order
        // number — at checkout too, so a status change in the same request
        // finds the row just created. With dedup on, the studio asked for one
        // row per customer; the status change joins that row like any write.
        $dedupOn    = (bool) get_option(Plugin::OPTION_DEDUP_ENABLED, false);
        $matchField = $dedupOn ? '' : 'order_number';

        $this->push('woocommerce-orders', 'WooCommerce Orders', $fields, $submittedAt, $matchField);
    }

    /** "2× Drop-in Pass, 1× Mat Rental" */
    private function items(object $order): string
    {
        if (!method_exists($order, 'get_items')) {
            return '';
        }
        $lines = [];
        foreach ((array) $order->get_items() as $item) {
            if (!is_object($item) || !method_exists($item, 'get_name')) {
                continue;
            }
            $qty     = method_exists($item, 'get_quantity') ? (int) $item->get_quantity() : 1;
            $lines[] = $qty . '× ' . (string) $item->get_name();
        }
        return implode(', ', $lines);
    }
}
