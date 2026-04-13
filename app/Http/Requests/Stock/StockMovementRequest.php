<?php

namespace App\Http\Requests\Stock;

use Illuminate\Foundation\Http\FormRequest;

class StockMovementRequest extends FormRequest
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
            'stock_item_id' => 'required|exists:stock_items,id',
            'quantity' => 'required|integer', // Can be negative for 'out' if type is handled in logic
            'type' => 'required|in:in,out',
            'reason' => 'required|string|max:255',
            'employee_id' => 'nullable|exists:employees,id',
            'notes' => 'nullable|string'
        ];
    }
}
