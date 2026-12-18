<?php

use App\Modules\Venue\Application\Services\CourtGuestClock;

require __DIR__.'/../../app/Modules/Venue/Application/Services/CourtGuestClock.php';

$state = null;
function step(string $op, int $time, int $expected, string $visit = 'a'): void
{
    global $state;
    $state = CourtGuestClock::advance($state, $visit, $op, $time, 90000);
    if ($state['remaining'] !== $expected) {
        throw new RuntimeException($op.' at '.$time.' remaining '.$state['remaining']);
    }
}

step('enter', 0, 90000);
step('near', 60000, 30000);
step('near', 60001, 59999);
step('near', 92000, 28000);
step('dialog', 93000, 27000);
step('flyer', 94000, 27000);
step('put', 120000, 27000);
step('end_dialog', 126000, 27000);
step('exit', 128000, 25000);
step('enter', 160000, 25000, 'b');
step('caught', 161000, 24000, 'b');
step('caught', 170000, 0, 'b');
step('enter', 1969999, 0, 'c');
step('enter', 1970000, 90000, 'd');
step('enter', 3860000, 90000, 'e');
echo "clock OK\n";
