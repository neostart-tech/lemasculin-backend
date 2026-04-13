<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class EmployeeAccessLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'employee_id', 'action', 'target_type', 
        'target_id', 'ip_address', 'user_agent', 'payload'
    ];

    protected $casts = [
        'payload' => 'array',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function target()
    {
        return $this->morphTo();
    }
}
