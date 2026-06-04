<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ServiceCategory extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'subtitle', 'order_index', 'is_active'];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
