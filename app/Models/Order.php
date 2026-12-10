<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $table = 'orders';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['delivery' => 'array', 'paid_at' => 'datetime', 'stock_reserved' => 'boolean'];
    }

    public function lines()
    {
        return $this->hasMany(OrderLine::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function staff()
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

    public function invoice()
    {
        return $this->hasOne(Invoice::class, 'order_id');
    }

    /** Une commande attend un paiement (ou doit en refaire un). */
    public function isPayable(): bool
    {
        return in_array($this->status, ['pending_payment', 'payment_failed'], true);
    }
}
