<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NotificationOutbox extends Model
{
    use HasFactory;

    protected $table = 'notification_outbox';

    protected $fillable = [
        'salon_id',
        'event_type',
        'aggregate_type',
        'aggregate_id',
        'recipient_type',
        'recipient_id',
        'channel',
        'destination',
        'payload',
        'deduplication_key',
        'status',
        'attempts',
        'available_at',
        'processing_at',
        'sent_at',
        'failed_at',
        'last_error',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'available_at' => 'datetime',
        'processing_at' => 'datetime',
        'sent_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function salon()
    {
        return $this->belongsTo(
            Salon::class
        );
    }
}
