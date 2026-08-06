<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class EmployeePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['admin', 'manager'], true);
    }

    public function view(User $user, Employee $employee): bool
    {
        if (!$this->sameSalon($user, $employee)) {
            return false;
        }

        return in_array($user->role, ['admin', 'manager'], true)
            || (int) $user->id === (int) $employee->user_id;
    }

    public function update(User $user, Employee $employee): bool
    {
        return $this->sameSalon($user, $employee)
            && in_array($user->role, ['admin', 'manager'], true);
    }

    public function manageAvailability(
        User $user,
        Employee $employee
    ): bool {
        return $this->sameSalon($user, $employee)
            && in_array($user->role, ['admin', 'manager'], true);
    }

    private function sameSalon(
        User $user,
        Employee $employee
    ): bool {
        return (int) $user->salon_id === (int) $employee->salon_id;
    }
}
