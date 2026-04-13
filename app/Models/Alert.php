<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Alert extends Model
{
    use HasFactory;

    protected $fillable = [
        'type', 'severity', 'title', 'message', 
        'client_id', 'read_at', 'is_actionable', 'data'
    ];

    protected $casts = [
        'read_at' => 'datetime',
        'is_actionable' => 'boolean',
        'data' => 'array',
    ];

    public function client()
    {
        return $this->belongsTo(Client::class);
    }
}
