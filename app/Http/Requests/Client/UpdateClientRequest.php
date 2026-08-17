<?php

namespace App\Http\Requests\Client;

use App\Support\PhoneNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use libphonenumber\PhoneNumberUtil;

class UpdateClientRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $input = [];

        if (is_string($this->input('email'))) {
            $input['email'] = mb_strtolower(
                trim($this->input('email'))
            );
        }

        if (is_string($this->input('phone_country'))) {
            $input['phone_country'] = strtoupper(
                trim($this->input('phone_country'))
            );
        }

        if (is_string($this->input('phone'))) {
            $phone = trim($this->input('phone'));
            $country = $input['phone_country']
                ?? $this->input('phone_country');

            $normalized = PhoneNormalizer::normalize(
                $phone,
                is_string($country)
                    ? $country
                    : null
            );

            $input['phone'] = $normalized !== ''
                ? $normalized
                : $phone;
        }

        if ($input !== []) {
            $this->merge($input);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        $id = $this->route('client')->id;
        $salonId = $this->user()->salon_id;
        $canonicalPhone = PhoneNormalizer::normalize(
            is_string($this->input('phone'))
                ? $this->input('phone')
                : null,
            is_string($this->input('phone_country'))
                ? $this->input('phone_country')
                : null
        );

        return [
            'first_name' => 'sometimes|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'email' => [
                'nullable',
                'email',
                Rule::unique(
                    'clients',
                    'email_normalized'
                )
                    ->where(
                        'salon_id',
                        $salonId
                    )
                    ->ignore($id),
            ],
            'phone' => [
                'sometimes',
                'string',
                Rule::unique(
                    'clients',
                    $canonicalPhone !== ''
                        ? 'phone_normalized'
                        : 'phone'
                )
                    ->where(
                        'salon_id',
                        $salonId
                    )
                    ->ignore($id),
                function (
                    string $attribute,
                    mixed $value,
                    \Closure $fail
                ): void {
                    $country = $this->input(
                        'phone_country'
                    );

                    if (
                        !is_string($country)
                        || $country === ''
                        || !in_array(
                            $country,
                            PhoneNumberUtil::getInstance()
                                ->getSupportedRegions(),
                            true
                        )
                    ) {
                        return;
                    }

                    if (
                        PhoneNormalizer::normalize(
                            is_string($value)
                                ? $value
                                : null,
                            $country
                        ) === ''
                    ) {
                        $fail(
                            'Le numéro de téléphone est invalide '
                            .'pour le pays indiqué.'
                        );
                    }
                },
            ],
            'phone_country' => [
                'nullable',
                'string',
                'size:2',
                Rule::in(
                    PhoneNumberUtil::getInstance()
                        ->getSupportedRegions()
                ),
            ],
            'birthday' => 'nullable|date',
            'gender' => 'nullable|in:male,female,other',
            'client_category_id' => [
                'sometimes',
                'integer',
                Rule::exists('client_categories', 'id')
                    ->where('salon_id', $salonId),
            ],
            'preferences' => 'nullable|array',
        ];
    }
}
