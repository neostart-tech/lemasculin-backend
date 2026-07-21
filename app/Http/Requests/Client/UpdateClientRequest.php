<?php

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateClientRequest extends FormRequest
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
        $id = $this->route('client')->id;
        return [
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'email' => [
                'nullable',
                'email',
                Rule::unique('clients', 'email')
                    ->where('salon_id', $this->user()->salon_id)
                    ->ignore($id),
            ],
            'phone' => [
                'sometimes',
                'string',
                Rule::unique('clients', 'phone')
                    ->where('salon_id', $this->user()->salon_id)
                    ->ignore($id),
            ],
            'birthday' => 'nullable|date',
            'gender' => 'nullable|in:male,female,other',
            'client_category_id' => 'sometimes|exists:client_categories,id',
            'preferences' => 'nullable|array'
        ];
    }
}
