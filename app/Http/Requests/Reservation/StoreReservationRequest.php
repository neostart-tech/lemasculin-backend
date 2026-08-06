<?php

namespace App\Http\Requests\Reservation;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReservationRequest extends FormRequest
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
            'service_id' => [
                'required',
                'integer',
                Rule::exists('services', 'id')
                    ->where('salon_id', $salonId),
            ],
            'employee_id' => [
                'required',
                'integer',
                Rule::exists('employees', 'id')
                    ->where('salon_id', $salonId),
            ],
            'scheduled_at' => [
                'required',
                'date_format:Y-m-d H:i:s',
            ],
            'notes' => [
                'nullable',
                'string',
            ],
        ];
    }
}
