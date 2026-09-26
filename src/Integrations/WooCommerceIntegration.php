<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WooCommerce orders → Notion. One logical "form" (WooCommerce Orders) so all
 * orders share a column set; the customer Email field lets dedup merge a
 * customer's orders into one row with a per-order log appended to the page body.
 */
final class WooCommerceIntegration extends AbstractIntegration
{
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
    }

    /** @param mixed $orderOrId order id (classic) or WC_Order (store API) */
    public function handle(mixed $orderOrId): void
    {
        if (!function_exists('wc_get_order')) {
            return;
        }
        $order = is_object($orderOrId) ? $orderOrId : wc_get_order($orderOrId);
        if (!is_object($order) || !method_exists($order, 'get_billing_email')) {
            return;
        }

        $email = (string) $order->get_billing_email();
        $name  = trim((string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name());

        $created   = method_exists($order, 'get_date_created') ? $order->get_date_created() : null;
        $createdTs = is_object($created) && method_exists($created, 'getTimestamp') ? $created->getTimestamp() : time();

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

        $this->push('woocommerce-orders', 'WooCommerce Orders', $fields, $createdTs);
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
