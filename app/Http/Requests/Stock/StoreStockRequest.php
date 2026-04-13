<?php

namespace App\Http\Requests\Stock;

use Illuminate\Foundation\Http\FormRequest;

class StoreStockRequest extends FormRequest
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
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'sku' => 'nullable|string|unique:stock_items,sku',
            'current_stock' => 'required|integer|min:0',
            'min_stock' => 'sometimes|integer|min:0',
            'unit' => 'sometimes|string|max:50',
            'unit_price' => 'nullable|numeric|min:0',
            'is_active' => 'sometimes|boolean'
        ];
    }
}
