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
                'nullable',
                'integer',
                Rule::exists('reservations', 'id')
                    ->where('salon_id', $salonId),
            ],
            'order_id' => [
                'nullable',
                Rule::exists('orders', 'id')
                    ->where('salon_id', $salonId),
            ],
            'amount' => [
                'required',
                'numeric',
                'min:0.01',
            ],
            'purpose' => [
                'sometimes',
                'string',
                Rule::in([
                    'full',
                    'deposit',
                    'balance',
                    'refund',
                ]),
            ],
            'payment_method' => [
                'required',
                'string',
                'max:50',
            ],
            'status' => [
                'sometimes',
                'string',
                Rule::in([
                    'paid',
                    'pending',
                    'failed',
                    'refunded',
                ]),
            ],
            'transaction_id' => [
                'nullable',
                'string',
                'max:255',
            ],
            'details' => [
                'nullable',
                'array',
            ],
        ];
    }
}
