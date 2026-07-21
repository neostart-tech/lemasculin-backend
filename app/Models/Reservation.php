<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Reservation extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id', 'client_id', 'service_id', 'employee_id',
        'scheduled_at', 'status', 'notes', 'total_price'
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'total_price' => 'decimal:2',
    ];

    protected $hidden = [
        'salon_id',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function log()
    {
        return $this->hasOne(ServiceLog::class);
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }
}
