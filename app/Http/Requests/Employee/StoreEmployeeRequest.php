<?php

namespace App\Http\Requests\Employee;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'phone' => [
                'nullable',
                'string',
                Rule::unique('employees', 'phone')->where('salon_id', $this->user()->salon_id),
            ],
            'position' => 'sometimes|string|max:255',
            'hire_date' => 'nullable|date',
            'user_id' => [
                'nullable',
                Rule::exists('users', 'id')->where('salon_id', $this->user()->salon_id),
            ],
            'is_active' => 'sometimes|boolean'
        ];
    }
}
