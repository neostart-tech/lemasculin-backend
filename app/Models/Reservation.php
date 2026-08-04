<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Reservation extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'client_id',
        'service_id',
        'employee_id',
        'scheduled_at',
        'status',
        'notes',
        'total_price',
        'deposit_required_amount',
        'deposit_paid_amount',
        'reschedule_count',
        'last_rescheduled_at',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'total_price' => 'decimal:2',
        'deposit_required_amount' => 'decimal:2',
        'deposit_paid_amount' => 'decimal:2',
        'reschedule_count' => 'integer',
        'last_rescheduled_at' => 'datetime',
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

    /**
     * Relation historique conservée pour préserver la compatibilité.
     */
    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function reschedules()
    {
        return $this->hasMany(ReservationReschedule::class);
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
