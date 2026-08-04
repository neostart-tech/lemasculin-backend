<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use LogicException;

class EmployeeService extends Pivot
{
    public $incrementing = true;

    protected $table = 'employee_service';

    protected $fillable = [
        'salon_id',
        'employee_id',
        'service_id',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $assignment): void {
            $employee = Employee::query()->findOrFail(
                $assignment->employee_id
            );

            $service = Service::query()->findOrFail(
                $assignment->service_id
            );

            $employeeSalonId = (int) $employee->salon_id;
            $serviceSalonId = (int) $service->salon_id;

            if ($employeeSalonId !== $serviceSalonId) {
                throw new LogicException(
                    'Employee and service must belong to the same salon.'
                );
            }

            if ($assignment->salon_id === null) {
                $assignment->salon_id = $employeeSalonId;
            }

            if ((int) $assignment->salon_id !== $employeeSalonId) {
                throw new LogicException(
                    'The employee service assignment has an invalid salon.'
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

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
