<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Appointment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'name', 'phone', 'address', 'tonnage', 'date', 'time',
        'google_event_id', 'status', 'source',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
    ];
}
