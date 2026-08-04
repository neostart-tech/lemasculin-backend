<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\CurrentSalon;
use App\Services\EmployeeAvailabilityManagementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class EmployeeAvailabilityController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly EmployeeAvailabilityManagementService $management
    ) {
    }

    public function show(Request $request, int $employee)
    {
        $employeeModel = $this->employeeForRequest($request, $employee);

        return response()->json([
            'employee' => $employeeModel->only([
                'id',
                'user_id',
                'first_name',
                'last_name',
                'phone',
                'position',
                'hire_date',
                'is_active',
            ]),
            'services' => $employeeModel
                ->services()
                ->orderBy('services.name')
                ->get(),
            'working_hours' => $employeeModel
                ->workingHours()
                ->orderBy('day_of_week')
                ->orderBy('start_time')
                ->get(),
            'unavailabilities' => $employeeModel
                ->unavailabilities()
                ->orderByDesc('starts_at')
                ->get(),
        ]);
    }

    public function updateServices(Request $request, int $employee)
    {
        $employeeModel = $this->employeeForRequest($request, $employee);

        $validated = $request->validate([
            'services' => ['present', 'array', 'max:200'],
            'services.*' => ['integer', 'distinct', 'min:1'],
        ]);

        return response()->json([
            'services' => $this->management->syncServices(
                $employeeModel,
                $validated['services']
            ),
        ]);
    }

    public function updateWorkingHours(Request $request, int $employee)
    {
        $employeeModel = $this->employeeForRequest($request, $employee);

        $validated = $request->validate([
            'working_hours' => ['present', 'array', 'max:50'],
            'working_hours.*.day_of_week' => [
                'required',
                'integer',
                'between:1,7',
            ],
            'working_hours.*.start_time' => [
                'required',
                'date_format:H:i',
            ],
            'working_hours.*.end_time' => [
                'required',
                'date_format:H:i',
            ],
            'working_hours.*.is_active' => [
                'sometimes',
                'boolean',
            ],
        ]);

        return response()->json([
            'working_hours' => $this->management->replaceWorkingHours(
                $employeeModel,
                $validated['working_hours']
            ),
        ]);
    }

    public function indexUnavailabilities(
        Request $request,
        int $employee
    ) {
        $employeeModel = $this->employeeForRequest($request, $employee);

        return response()->json(
            $employeeModel
                ->unavailabilities()
                ->orderByDesc('starts_at')
                ->get()
        );
    }

    public function storeUnavailability(
        Request $request,
        int $employee
    ) {
        $employeeModel = $this->employeeForRequest($request, $employee);

        $validated = $request->validate([
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
            'type' => [
                'required',
                'string',
                'in:absence,conge,pause,maladie,formation,indisponibilite',
            ],
            'reason' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        return response()->json(
            $this->management->createUnavailability(
                $employeeModel,
                $request->user(),
                $validated
            ),
            201
        );
    }

    public function destroyUnavailability(
        Request $request,
        int $employee,
        int $unavailability
    ) {
        $employeeModel = $this->employeeForRequest($request, $employee);

        $this->management->deleteUnavailability(
            $employeeModel,
            $unavailability
        );

        return response()->json(null, 204);
    }

    private function employeeForRequest(
        Request $request,
        int $employeeId
    ): Employee {
        $salon = $this->currentSalon->forRequest($request);

        $employee = Employee::query()
            ->where('salon_id', $salon->id)
            ->findOrFail($employeeId);

        Gate::authorize('manageAvailability', $employee);

        return $employee;
    }
}
