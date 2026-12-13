<?php

declare(strict_types=1);

namespace LiteCartShippo\LiteCart;

final class ModuleSettings
{
    /**
     * @return array<string, mixed>
     */
    public static function get(string $moduleId = 'sm_shippo'): array
    {
        $module = new \ent_module($moduleId);
        $settings = $module->data['settings'] ?? [];

        return is_array($settings) ? $settings : [];
    }
}
