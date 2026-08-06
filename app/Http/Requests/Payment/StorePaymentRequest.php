<?php

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $salonId = $this->user()->salon_id;

        return [
            'client_id' => [
                'required',
                'integer',
                Rule::exists('clients', 'id')
                    ->where('salon_id', $salonId),
            ],
            'reservation_id' => [
                'required_without:order_id',
                Rule::prohibitedIf(
                    fn (): bool => $this->filled('order_id')
                ),
                'nullable',
                'integer',
                Rule::exists('reservations', 'id')
                    ->where('salon_id', $salonId),
            ],
            'order_id' => [
                'required_without:reservation_id',
                Rule::prohibitedIf(
                    fn (): bool => $this->filled(
                        'reservation_id'
                    )
                ),
                'nullable',
                'string',
                'uuid',
                Rule::exists('orders', 'id')
                    ->where('salon_id', $salonId),
            ],
            'amount' => [
                'required',
                'numeric',
                'decimal:0,2',
                'min:0.01',
            ],
            'purpose' => [
                'sometimes',
                'string',
                Rule::in([
                    'full',
                    'deposit',
                    'balance',
                ]),
            ],
            'payment_method' => [
                'required',
                'string',
                'max:50',
            ],
            'status' => [
                'prohibited',
            ],
            'transaction_id' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('payments', 'transaction_id'),
            ],
            'details' => [
                'nullable',
                'array',
            ],
        ];
    }
}
