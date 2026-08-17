<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SitePage extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'slug',
        'title',
        'content',
        'is_active',
        'seo',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'seo' => 'array',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }
}
