<?php

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClientRequest extends FormRequest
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
            'email' => [
                'nullable',
                'email',
                Rule::unique('clients', 'email')->where('salon_id', $this->user()->salon_id),
            ],
            'phone' => [
                'required',
                'string',
                Rule::unique('clients', 'phone')->where('salon_id', $this->user()->salon_id),
            ],
            'birthday' => 'nullable|date',
            'gender' => 'nullable|in:male,female,other',
            'client_category_id' => 'required|exists:client_categories,id',
            'preferences' => 'nullable|array'
        ];
    }
}
