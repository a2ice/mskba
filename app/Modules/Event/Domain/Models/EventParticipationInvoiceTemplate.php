<?php

namespace App\Modules\Event\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['owner_user_id', 'name', 'title', 'description', 'payment_instructions'])]
final class EventParticipationInvoiceTemplate extends Model {}
