<?php

namespace App\Http\Controllers;

use App\Http\Requests\Employee\StorePermissionRequest;
use App\Models\Employee;
use App\Models\EmployeePermission;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PermissionController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'employee_id' => [
                'required',
                'integer',
                Rule::exists('employees', 'id')
                    ->where('salon_id', $salon->id),
            ],
        ]);

        $employee = Employee::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($validated['employee_id']);

        return EmployeePermission::query()
            ->where('employee_id', $employee->id)
            ->get();
    }

    public function store(StorePermissionRequest $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $validated = $request->validated();

        $employee = Employee::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($validated['employee_id']);

        $permission = EmployeePermission::query()->updateOrCreate(
            [
                'employee_id' => $employee->id,
                'permission_name' => $validated['permission_name'],
            ],
            [
                'granted' => $validated['granted'],
                'notes' => $validated['notes'] ?? null,
            ]
        );

        return response()->json($permission, 201);
    }
}
