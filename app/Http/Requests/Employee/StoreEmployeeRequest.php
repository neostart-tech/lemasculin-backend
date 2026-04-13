<?php

namespace App\Http\Requests\Employee;

use Illuminate\Foundation\Http\FormRequest;

class StoreEmployeeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'first_name' => 'required|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|unique:employees,phone',
            'position' => 'sometimes|string|max:255',
            'hire_date' => 'nullable|date',
            'user_id' => 'nullable|exists:users,id',
            'is_active' => 'sometimes|boolean'
        ];
    }
}
