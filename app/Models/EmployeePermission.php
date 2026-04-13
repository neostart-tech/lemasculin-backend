<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class EmployeePermission extends Model
{
    use HasFactory;

    protected $fillable = ['employee_id', 'permission_name', 'granted', 'notes'];

    protected $casts = [
        'granted' => 'boolean',
    ];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }
}
