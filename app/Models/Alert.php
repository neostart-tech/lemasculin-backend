<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Alert extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'type',
        'severity',
        'title',
        'message',
        'client_id',
        'read_at',
        'is_actionable',
        'data',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected $casts = [
        'read_at' => 'datetime',
        'is_actionable' => 'boolean',
        'data' => 'array',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }
}
