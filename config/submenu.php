<?php

use App\Presentation\Navigation\Menus\EventsSubmenu;
use App\Presentation\Navigation\Menus\EventShowSubmenu;
use App\Presentation\Navigation\Menus\VenuesSubmenu;
use App\Presentation\Navigation\Menus\VenueShowSubmenu;

return [
    /*
    |--------------------------------------------------------------------------
    | Context submenus
    |--------------------------------------------------------------------------
    |
    | Exact URL matches have priority over section patterns. Each matching
    | section delegates its items to a MenuHandler, just like config/menus.php.
    |
    */
    'sections' => [
        'venues.show' => [
            'pattern' => '#^/venues/[^/]+$#',
            'routes' => ['venues.show'],
            'parent' => 'venues',
            'include_parent' => true, // Keep the shared «Создать» action on venue details.
            'handler' => VenueShowSubmenu::class,
        ],
        'venues' => [
            'pattern' => '#^/venues(?:/|$)#',
            'handler' => VenuesSubmenu::class,
        ],
        'events.show' => [
            'pattern' => '#^/events/[^/]+(?:/(?:edit|publications|management))?$#',
            'routes' => ['events.show', 'events.edit', 'events.publications.show', 'events.management'],
            'parent' => 'events', 'include_parent' => true,
            'handler' => EventShowSubmenu::class,
        ],
        'events' => [
            'exact' => [],
            'pattern' => '#^/events(?:/|$)#',
            'handler' => EventsSubmenu::class,
        ],
    ],
];
