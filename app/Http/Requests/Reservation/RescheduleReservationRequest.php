<?php

namespace App\Http\Requests\Reservation;

use Illuminate\Foundation\Http\FormRequest;

class RescheduleReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => [
                'required',
                'date_format:Y-m-d',
            ],
            'time' => [
                'required',
                'date_format:H:i',
            ],
            'expert' => [
                'nullable',
                'string',
                'max:50',
                function (
                    string $attribute,
                    mixed $value,
                    \Closure $fail
                ): void {
                    if (
                        $value !== null
                        && $value !== ''
                        && $value !== 'dispo'
                        && !ctype_digit((string) $value)
                    ) {
                        $fail(
                            'L’expert sélectionné est invalide.'
                        );
                    }
                },
            ],
            'reason' => [
                'nullable',
                'string',
                'max:1000',
            ],
        ];
    }
}
