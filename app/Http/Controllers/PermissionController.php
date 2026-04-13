<?php

namespace App\Http\Controllers;

use App\Models\EmployeePermission;
use App\Http\Requests\Employee\StorePermissionRequest;
use Illuminate\Http\Request;

class PermissionController extends Controller
{
    /**
     * Display a listing of permissions for a specific employee.
     */
    public function index(Request $request)
    {
        $request->validate(['employee_id' => 'required|exists:employees,id']);
        return EmployeePermission::where('employee_id', $request->employee_id)->get();
    }

    /**
     * Assign or revoke a permission.
     */
    public function store(StorePermissionRequest $request)
    {
        $permission = EmployeePermission::updateOrCreate(
            ['employee_id' => $request->employee_id, 'permission_name' => $request->permission_name],
            ['granted' => $request->granted, 'notes' => $request->notes]
        );

        return response()->json($permission, 201);
    }
}
