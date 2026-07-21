<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Referral extends Model
{
    use HasFactory;

    protected $fillable = [
        'origin_salon_id',
        'conversion_salon_id',
        'referrer_id',
        'referree_id',
        'code',
        'points_awarded',
        'status',
        'converted_at',
        'notes',
    ];

    protected $hidden = [
        'origin_salon_id',
        'conversion_salon_id',
    ];

    protected $casts = [
        'converted_at' => 'datetime',
    ];

    public function originSalon()
    {
        return $this->belongsTo(Salon::class, 'origin_salon_id');
    }

    public function conversionSalon()
    {
        return $this->belongsTo(Salon::class, 'conversion_salon_id');
    }

    public function referrer()
    {
        return $this->belongsTo(Client::class, 'referrer_id');
    }

    public function referree()
    {
        return $this->belongsTo(Client::class, 'referree_id');
    }
}
