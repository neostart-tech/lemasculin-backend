<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Service extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'name',
        'description',
        'price',
        'duration_minutes',
        'is_active',
        'category_name',
        'category_subtitle',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'price' => 'decimal:2',
    ];

    protected $hidden = [
        'salon_id',
    ];

    public function salon()
    {
        return $this->belongsTo(Salon::class);
    }

    public function employees()
    {
        return $this->belongsToMany(Employee::class)
            ->using(EmployeeService::class)
            ->withTimestamps();
    }

    public function reservations()
    {
        return $this->hasMany(Reservation::class);
    }

    public function serviceLogs()
    {
        return $this->hasMany(ServiceLog::class);
    }
}
