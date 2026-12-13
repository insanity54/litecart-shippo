<?php

declare(strict_types=1);

return $app_config = [
    'name' => language::translate('title_shippo', 'Shippo'),
    'default' => 'orders',
    'priority' => 55,
    'theme' => [
        'color' => '#0ea5b7',
        'icon' => 'fa-truck',
    ],
    'menu' => [
        [
            'title' => language::translate('title_shippo_labels', 'Labels'),
            'doc' => 'orders',
        ],
        [
            'title' => language::translate('title_shippo_settings', 'Settings'),
            'doc' => 'settings',
        ],
    ],
    'docs' => [
        'orders' => 'orders.inc.php',
        'order' => 'order.inc.php',
        'settings' => 'settings.inc.php',
    ],
];
