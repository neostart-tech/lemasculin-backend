<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Referral extends Model
{
    use HasFactory;

    protected $fillable = [
        'referrer_id', 'referree_id', 'code', 
        'points_awarded', 'status', 'converted_at', 'notes'
    ];

    protected $casts = [
        'converted_at' => 'datetime',
    ];

    public function referrer()
    {
        return $this->belongsTo(Client::class, 'referrer_id');
    }

    public function referree()
    {
        return $this->belongsTo(Client::class, 'referree_id');
    }
}
