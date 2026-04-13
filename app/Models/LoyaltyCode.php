<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LoyaltyCode extends Model
{
    use HasFactory;

    protected $fillable = [
        'code', 'percentage', 'user_id', 'used_at'
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
