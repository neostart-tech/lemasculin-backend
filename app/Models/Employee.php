<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Employee extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'user_id',
        'first_name',
        'last_name',
        'phone',
        'position',
        'hire_date',
        'is_active',
    ];

    protected $casts = [
        'hire_date' => 'date',
        'is_active' => 'boolean',
    ];

    protected $hidden = [
        'salon_id',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function services()
    {
        return $this->belongsToMany(Service::class)
            ->using(EmployeeService::class)
            ->withTimestamps();
    }

    public function workingHours()
    {
        return $this->hasMany(EmployeeWorkingHour::class);
    }

    public function unavailabilities()
    {
        return $this->hasMany(EmployeeUnavailability::class);
    }

    public function reservations()
    {
        return $this->hasMany(Reservation::class);
    }

    public function serviceLogs()
    {
        return $this->hasMany(ServiceLog::class);
    }

    public function permissions()
    {
        return $this->hasMany(EmployeePermission::class);
    }

    public function accessLogs()
    {
        return $this->hasMany(EmployeeAccessLog::class);
    }
}
