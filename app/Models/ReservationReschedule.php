<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ReservationReschedule extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'reservation_id',
        'old_employee_id',
        'new_employee_id',
        'rescheduled_by_user_id',
        'old_scheduled_at',
        'new_scheduled_at',
        'source',
        'was_free',
        'reason',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected $casts = [
        'old_scheduled_at' => 'datetime',
        'new_scheduled_at' => 'datetime',
        'was_free' => 'boolean',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    public function reservation()
    {
        return $this->belongsTo(Reservation::class);
    }

    public function oldEmployee()
    {
        return $this->belongsTo(
            Employee::class,
            'old_employee_id'
        );
    }

    public function newEmployee()
    {
        return $this->belongsTo(
            Employee::class,
            'new_employee_id'
        );
    }

    public function rescheduledBy()
    {
        return $this->belongsTo(
            User::class,
            'rescheduled_by_user_id'
        );
    }
}
