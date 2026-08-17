<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CurrentSalon;
use App\Support\PhoneNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use libphonenumber\PhoneNumberUtil;

class UserController extends Controller
{
    private const ROLES = [
        'admin',
        'manager',
        'staff',
        'client',
    ];

    private const MANAGER_ASSIGNABLE_ROLES = [
        'staff',
        'client',
    ];

    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return response()->json(
            User::query()
                ->where('salon_id', $salon->id)
                ->where('id', '!=', $request->user()->id)
                ->orderBy('id')
                ->get()
        );
    }

    public function show(Request $request, User $user)
    {
        $this->assertSalonAccess($request, $user);

        return response()->json($user);
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'nullable',
                'email',
                'max:255',
            ],
            'phone' => [
                'nullable',
                'string',
                'max:64',
            ],
            'phone_country' => [
                'nullable',
                'string',
                'size:2',
                function (
                    string $attribute,
                    mixed $value,
                    \Closure $fail
                ): void {
                    if (!$this->isSupportedPhoneRegion($value)) {
                        $fail(
                            'Le pays du numéro de téléphone est invalide.'
                        );
                    }
                },
            ],
            'role' => [
                'required',
                'string',
                Rule::in(self::ROLES),
            ],
            'password' => [
                'required',
                'string',
                'min:8',
                'confirmed',
            ],
            'active' => ['sometimes', 'boolean'],
        ]);

        $email = $this->normalizeEmail(
            $validated['email'] ?? null
        );

        $phone = $this->normalizePhoneInput(
            $validated['phone'] ?? null,
            $validated['phone_country'] ?? null,
            array_key_exists('phone_country', $validated)
        );

        $this->assertIdentityPresent(
            $email,
            $phone
        );

        $this->assertIdentityUnique(
            $salon->id,
            $email,
            $phone
        );

        $this->assertCanAssignRole(
            $request->user(),
            $validated['role']
        );

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => $validated['name'],
            'email' => $email,
            'phone' => $phone,
            'password' => Hash::make(
                $validated['password']
            ),
            'role' => $validated['role'],
            'active' => (bool) (
                $validated['active'] ?? true
            ),
        ]);

        return response()->json($user, 201);
    }

    public function update(
        Request $request,
        User $user
    ) {
        $this->assertSalonAccess($request, $user);
        $this->assertCanManageUser(
            $request->user(),
            $user
        );

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'nullable',
                'email',
                'max:255',
            ],
            'phone' => [
                'nullable',
                'string',
                'max:64',
            ],
            'phone_country' => [
                'nullable',
                'string',
                'size:2',
                function (
                    string $attribute,
                    mixed $value,
                    \Closure $fail
                ): void {
                    if (!$this->isSupportedPhoneRegion($value)) {
                        $fail(
                            'Le pays du numéro de téléphone est invalide.'
                        );
                    }
                },
            ],
            'role' => [
                'required',
                'string',
                Rule::in(self::ROLES),
            ],
            'password' => [
                'sometimes',
                'nullable',
                'string',
                'min:8',
                'confirmed',
            ],
            'active' => ['sometimes', 'boolean'],
        ]);

        $actor = $request->user();

        $this->assertCanAssignRole(
            $actor,
            $validated['role']
        );

        if ((int) $actor->id === (int) $user->id) {
            abort_if(
                array_key_exists('active', $validated)
                && !(bool) $validated['active'],
                403,
                'Vous ne pouvez pas désactiver votre propre compte.'
            );

            abort_if(
                $validated['role'] !== $user->role,
                403,
                'Vous ne pouvez pas modifier votre propre rôle.'
            );
        }

        $email = array_key_exists('email', $validated)
            ? $this->normalizeEmail($validated['email'])
            : $user->email_normalized;

        $phoneInputWasProvided = array_key_exists(
            'phone',
            $validated
        );

        $phone = $phoneInputWasProvided
            ? $this->normalizePhoneInput(
                $validated['phone'],
                $validated['phone_country'] ?? null,
                array_key_exists(
                    'phone_country',
                    $validated
                )
            )
            : $user->phone_normalized;

        if (
            array_key_exists('phone_country', $validated)
            && !$phoneInputWasProvided
        ) {
            throw ValidationException::withMessages([
                'phone_country' => [
                    'Le pays du téléphone nécessite un numéro.',
                ],
            ]);
        }

        $this->assertIdentityPresent(
            $email,
            $phone
        );

        /*
         * Login identities must never be replaced directly from the
         * administration endpoint. A real identity change is completed only
         * after the new destination has been verified through the dedicated
         * OTP flow. Formatting-only updates of the same canonical identity
         * remain harmless and are still accepted.
         */
        if (
            $email !== $user->email_normalized
        ) {
            throw ValidationException::withMessages([
                'email' => [
                    'Utilisez le flux de vérification pour modifier '
                    .'l’adresse email de connexion.',
                ],
            ]);
        }

        if (
            $phone !== $user->phone_normalized
        ) {
            throw ValidationException::withMessages([
                'phone' => [
                    'Utilisez le flux de vérification pour modifier '
                    .'le numéro de téléphone de connexion.',
                ],
            ]);
        }

        $this->assertIdentityUnique(
            $user->salon_id,
            $email,
            $phone,
            $user->id
        );

        $passwordChanged = (
            array_key_exists('password', $validated)
            && $validated['password'] !== null
        );

        $deactivated = (
            array_key_exists('active', $validated)
            && !(bool) $validated['active']
        );

        $roleChanged = (
            $validated['role'] !== $user->role
        );

        $phoneChanged = (
            $phone !== $user->phone_normalized
        );

        $attributes = [
            'name' => $validated['name'],
            'role' => $validated['role'],
        ];

        if (array_key_exists('email', $validated)) {
            $attributes['email'] = $email;
        }

        if ($phoneInputWasProvided) {
            $attributes['phone'] = $phone;
        }

        if (array_key_exists('active', $validated)) {
            $attributes['active'] = (
                (bool) $validated['active']
            );
        }

        if ($passwordChanged) {
            $attributes['password'] = Hash::make(
                $validated['password']
            );
        }

        if ($phoneChanged) {
            $user->forceFill([
                'phone_verified_at' => null,
            ]);
        }

        $user->fill($attributes);
        $user->save();

        /*
         * Toute modification sensible invalide les sessions existantes.
         * Un simple reformattage du même numéro E.164 n'est pas considéré
         * comme un changement d'identité.
         */
        if (
            $passwordChanged
            || $deactivated
            || $roleChanged
            || $phoneChanged
        ) {
            $user->tokens()->delete();
        }

        return response()->json($user->fresh());
    }

    public function destroy(
        Request $request,
        User $user
    ) {
        $this->assertSalonAccess($request, $user);
        $this->assertCanManageUser(
            $request->user(),
            $user
        );

        abort_if(
            (int) $request->user()->id === (int) $user->id,
            403,
            'Vous ne pouvez pas supprimer votre propre compte.'
        );

        $user->tokens()->delete();
        $user->delete();

        return response()->json(null, 204);
    }

    private function normalizeEmail(
        mixed $email
    ): ?string {
        if (!is_string($email)) {
            return null;
        }

        $normalized = mb_strtolower(trim($email));

        return $normalized === ''
            ? null
            : $normalized;
    }

    private function normalizePhoneInput(
        mixed $phone,
        mixed $phoneCountry,
        bool $phoneCountryWasProvided
    ): ?string {
        if ($phone === null) {
            if ($phoneCountryWasProvided) {
                throw ValidationException::withMessages([
                    'phone_country' => [
                        'Le pays du téléphone nécessite un numéro.',
                    ],
                ]);
            }

            return null;
        }

        if (!is_string($phone)) {
            throw ValidationException::withMessages([
                'phone' => [
                    'Le numéro de téléphone est invalide.',
                ],
            ]);
        }

        $phone = trim($phone);

        if ($phone === '') {
            if ($phoneCountryWasProvided) {
                throw ValidationException::withMessages([
                    'phone_country' => [
                        'Le pays du téléphone nécessite un numéro.',
                    ],
                ]);
            }

            return null;
        }

        $region = is_string($phoneCountry)
            ? strtoupper(trim($phoneCountry))
            : null;

        $normalized = PhoneNormalizer::normalize(
            $phone,
            $region
        );

        if ($normalized === '') {
            throw ValidationException::withMessages([
                'phone' => [
                    'Le numéro de téléphone est invalide.',
                ],
            ]);
        }

        return $normalized;
    }

    private function isSupportedPhoneRegion(
        mixed $region
    ): bool {
        if (!is_string($region)) {
            return false;
        }

        $normalized = strtoupper(trim($region));

        return in_array(
            $normalized,
            PhoneNumberUtil::getInstance()
                ->getSupportedRegions(),
            true
        );
    }

    private function assertIdentityPresent(
        ?string $email,
        ?string $phone
    ): void {
        if ($email !== null || $phone !== null) {
            return;
        }

        throw ValidationException::withMessages([
            'identity' => [
                'Une adresse email ou un numéro de téléphone est requis.',
            ],
        ]);
    }

    private function assertIdentityUnique(
        int $salonId,
        ?string $email,
        ?string $phone,
        ?int $ignoreUserId = null
    ): void {
        if ($email !== null) {
            $query = User::query()
                ->where('salon_id', $salonId)
                ->where('email_normalized', $email);

            if ($ignoreUserId !== null) {
                $query->where('id', '!=', $ignoreUserId);
            }

            if ($query->exists()) {
                throw ValidationException::withMessages([
                    'email' => [
                        'Cette adresse email est déjà utilisée.',
                    ],
                ]);
            }
        }

        if ($phone !== null) {
            $query = User::query()
                ->where('salon_id', $salonId)
                ->where('phone_normalized', $phone);

            if ($ignoreUserId !== null) {
                $query->where('id', '!=', $ignoreUserId);
            }

            if ($query->exists()) {
                throw ValidationException::withMessages([
                    'phone' => [
                        'Ce numéro de téléphone est déjà utilisé.',
                    ],
                ]);
            }
        }
    }

    private function assertSalonAccess(
        Request $request,
        User $user
    ): void {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $user->salon_id === (int) $salon->id,
            404
        );
    }

    private function assertCanAssignRole(
        User $actor,
        string $role
    ): void {
        if ($actor->role === 'admin') {
            return;
        }

        abort_unless(
            $actor->role === 'manager'
            && in_array(
                $role,
                self::MANAGER_ASSIGNABLE_ROLES,
                true
            ),
            403,
            'Vous ne pouvez pas attribuer ce rôle.'
        );
    }

    private function assertCanManageUser(
        User $actor,
        User $target
    ): void {
        if ($actor->role === 'admin') {
            return;
        }

        abort_unless(
            $actor->role === 'manager'
            && in_array(
                $target->role,
                self::MANAGER_ASSIGNABLE_ROLES,
                true
            ),
            403,
            'Vous ne pouvez pas gérer ce compte.'
        );
    }
}
