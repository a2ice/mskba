<?php

namespace App\Modules\Identity\Domain\Enums;

/** Storage outcome only; never a participation or access decision. */
enum UserTrustGrantResult: string
{
    case Recorded = 'recorded';
    case AlreadyRecorded = 'already_recorded';
    case Suppressed = 'suppressed';
    case Unavailable = 'unavailable';
    case ConflictingSource = 'conflicting_source';
}
