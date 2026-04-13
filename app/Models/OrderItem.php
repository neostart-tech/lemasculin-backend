<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'id', 'order_id', 'stock_item_id', 'quantity', 'unit_price'
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function stockItem()
    {
        return $this->belongsTo(StockItem::class);
    }
}
