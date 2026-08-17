<?php

namespace App\Http\Requests\Employee;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePermissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $salonId = (int) $this->user()->salon_id;

        return [
            'employee_id' => [
                'required',
                'integer',
                Rule::exists('employees', 'id')
                    ->where('salon_id', $salonId),
            ],
            'permission_name' => ['required', 'string', 'max:255'],
            'granted' => ['required', 'boolean'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
