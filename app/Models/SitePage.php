<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class SitePage extends Model
{
    use HasFactory;

    protected $fillable = ['slug', 'title', 'content', 'is_active', 'seo'];

    protected $casts = [
        'is_active' => 'boolean',
        'seo' => 'array',
    ];
}
