<?php

declare(strict_types=1);

namespace GatherGrove\NotionSync;

if (!defined('ABSPATH')) {
    exit;
}

final class Autoloader
{
    private const PREFIX = 'GatherGrove\\NotionSync\\';

    public static function register(): void
    {
        spl_autoload_register([self::class, 'load']);
    }

    public static function load(string $class): void
    {
        if (!str_starts_with($class, self::PREFIX)) {
            return;
        }

        $relative = substr($class, strlen(self::PREFIX));
        $path = GATHER_GROVE_NOTION_SYNC_PLUGIN_DIR . 'src/' . str_replace('\\', '/', $relative) . '.php';

        if (is_file($path)) {
            require $path;
        }
    }
}
