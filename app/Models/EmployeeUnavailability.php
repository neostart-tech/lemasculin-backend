<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EmployeeUnavailability extends Model
{
    use HasFactory;

    protected $fillable = [
        'salon_id',
        'employee_id',
        'starts_at',
        'ends_at',
        'type',
        'reason',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    protected $hidden = [
        'salon_id',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $unavailability): void {
            $employee = Employee::query()->findOrFail(
                $unavailability->employee_id
            );

            $employeeSalonId = (int) $employee->salon_id;

            if ($unavailability->salon_id === null) {
                $unavailability->salon_id = $employeeSalonId;
            }

            if ((int) $unavailability->salon_id !== $employeeSalonId) {
                throw new LogicException(
                    'Unavailability must belong to the employee salon.'
                );
            }

            if ($unavailability->created_by === null) {
                return;
            }

            $creator = User::query()->findOrFail(
                $unavailability->created_by
            );

            if ((int) $creator->salon_id !== $employeeSalonId) {
                throw new LogicException(
                    'The unavailability creator must belong to the employee salon.'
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

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
