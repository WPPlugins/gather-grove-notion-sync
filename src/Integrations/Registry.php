<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync\Integrations;

if (!defined('ABSPATH')) {
    exit;
}

use GatherGrove\NotionSync\Plugin;

/**
 * Boots the bundled inbound integrations. Each adapter self-detects its host
 * platform; an available adapter registers its hooks unless the user has
 * disabled it in the Sources tab. Wired once from Plugin::boot() after
 * Api::init().
 */
final class Registry
{
    /** @var list<IntegrationInterface> */
    private array $integrations;

    /**
     * @param list<IntegrationInterface>|null $integrations Defaults to the
     *        bundled set; overridable for tests.
     */
    public function __construct(?array $integrations = null)
    {
        $this->integrations = $integrations ?? [
            new Cf7Integration(),
            new WpFormsIntegration(),
            new FluentFormsIntegration(),
            new WooCommerceIntegration(),
            new BookingIntegration(),
            new PulseIntegration(),
        ];
    }

    /** Register hooks for every available, user-enabled integration. */
    public function boot(): void
    {
        $disabled = $this->disabledIds();
        foreach ($this->integrations as $integration) {
            if ($integration->isAvailable() && !in_array($integration->id(), $disabled, true)) {
                $integration->register();
            }
        }
    }

    /**
     * Snapshot for the admin Sources tab.
     *
     * @return list<array{id:string,label:string,available:bool,enabled:bool}>
     */
    public function status(): array
    {
        $disabled = $this->disabledIds();
        $out = [];
        foreach ($this->integrations as $integration) {
            $out[] = [
                'id'        => $integration->id(),
                'label'     => $integration->label(),
                'available' => $integration->isAvailable(),
                'enabled'   => !in_array($integration->id(), $disabled, true),
            ];
        }
        return $out;
    }

    /** Valid source ids this registry manages (for sanitizing admin input). */
    public function ids(): array
    {
        return array_map(static fn(IntegrationInterface $i): string => $i->id(), $this->integrations);
    }

    /** @return list<string> source ids the user has switched off */
    private function disabledIds(): array
    {
        $raw = get_option(Plugin::OPTION_SOURCE_DISABLED, []);
        if (!is_array($raw)) {
            return [];
        }
        return array_values(array_filter(array_map('strval', $raw), static fn(string $v): bool => $v !== ''));
    }
}
