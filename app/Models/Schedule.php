<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Schedule extends Model
{
    use HasFactory;

    protected $fillable = [
        'service_id', 'starts_at', 'ends_at', 'is_available'
    ];

    public function service()
    {
        return $this->belongsTo(Service::class);
    }
}
