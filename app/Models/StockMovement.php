<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class StockMovement extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'stock_item_id', 'quantity', 'type', 'reason', 
        'user_id', 'employee_id', 'reservation_id', 'notes'
    ];

    protected $hidden = [
        'salon_id',
    ];


    public function stockItem()
    {
        return $this->belongsTo(StockItem::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }
}
