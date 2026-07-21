<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class StockItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'name', 'description', 'sku', 'current_stock', 
        'min_stock', 'unit', 'unit_price', 'is_active',
        'category', 'brand', 'status', 'image'
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'unit_price' => 'decimal:2',
    ];

    public function movements()
    {
        return $this->hasMany(StockMovement::class);
    }
}
