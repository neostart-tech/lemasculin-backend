<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeePermission;

class AccessControlService
{
    /**
     * Check if an employee has a specific permission.
     */
    public function hasPermission($employeeId, $permission)
    {
        $employee = Employee::find($employeeId);
        if (!$employee || !$employee->is_active) {
            return false;
        }

        return EmployeePermission::where('employee_id', $employeeId)
            ->where('permission_name', $permission)
            ->where('granted', true)
            ->exists();
    }
}
