<?php

namespace App\Http\Controllers;

use App\Http\Requests\Employee\StoreEmployeeRequest;
use App\Models\Employee;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;

class EmployeeController extends Controller
{
    public function __construct(private readonly CurrentSalon $currentSalon)
    {
    }

    /**
     * Display a listing of staff members.
     */
    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return Employee::query()
            ->where('salon_id', $salon->id)
            ->with('user')
            ->get();
    }

    /**
     * Add a new employee to the studio staff.
     */
    public function store(StoreEmployeeRequest $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $employee = Employee::create([
            ...$request->validated(),
            'salon_id' => $salon->id,
        ]);

        return response()->json($employee, 201);
    }

    /**
     * Display the profile of a staff member.
     */
    public function show(Request $request, Employee $employee)
    {
        $this->assertSalonAccess($request, $employee);

        return $employee->load(['user', 'permissions', 'accessLogs']);
    }

    /**
     * Update an existing staff member.
     */
    public function update(Request $request, Employee $employee)
    {
        $this->assertSalonAccess($request, $employee);
        $employee->update($request->all());

        return response()->json($employee);
    }

    /**
     * Remove the specified employee.
     */
    public function destroy(Request $request, Employee $employee)
    {
        $this->assertSalonAccess($request, $employee);
        $employee->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(Request $request, Employee $employee): void
    {
        $salon = $this->currentSalon->forRequest($request);
        abort_unless((int) $employee->salon_id === (int) $salon->id, 404);
    }
}
