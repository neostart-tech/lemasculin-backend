<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Http\Requests\Employee\StoreEmployeeRequest;
use Illuminate\Http\Request;

class EmployeeController extends Controller
{
    /**
     * Display a listing of staff members.
     */
    public function index()
    {
        return Employee::with('user')->get();
    }

    /**
     * Add a new employee to the studio staff.
     */
    public function store(StoreEmployeeRequest $request)
    {
        $employee = Employee::create($request->validated());
        return response()->json($employee, 201);
    }

    /**
     * Display the profile of a staff member.
     */
    public function show(Employee $employee)
    {
        return $employee->load(['user', 'permissions', 'accessLogs']);
    }

    /**
     * Update an existing staff member.
     */
    public function update(Request $request, Employee $employee)
    {
        $employee->update($request->all());
        return response()->json($employee);
    }

    /**
     * Remove the specified employee.
     */
    public function destroy(Employee $employee)
    {
        $employee->delete();
        return response()->json(null, 204);
    }
}
