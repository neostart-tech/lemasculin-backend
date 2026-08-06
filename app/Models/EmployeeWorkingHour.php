<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EmployeeWorkingHour extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'employee_id',
        'day_of_week',
        'start_time',
        'end_time',
        'is_active',
    ];

    protected $casts = [
        'day_of_week' => 'integer',
        'is_active' => 'boolean',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $workingHour): void {
            $employee = Employee::query()->findOrFail(
                $workingHour->employee_id
            );

            if ($workingHour->salon_id === null) {
                $workingHour->salon_id = $employee->salon_id;
            }

            if (
                (int) $workingHour->salon_id
                !== (int) $employee->salon_id
            ) {
                throw new LogicException(
                    'Working hours must belong to the employee salon.'
                );
            }
        });
    }

    public function salon(): BelongsTo
    {
        return $this->belongsTo(Salon::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
