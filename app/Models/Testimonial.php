<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Testimonial extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'client_name',
        'client_job',
        'content',
        'rating',
        'is_active',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'rating' => 'integer',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }
}
