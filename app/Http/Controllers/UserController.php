<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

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
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email'),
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

        $this->assertCanAssignRole(
            $request->user(),
            $validated['role']
        );

        $user = User::query()->create([
            'salon_id' => $salon->id,
            'name' => $validated['name'],
            'email' => mb_strtolower(
                trim($validated['email'])
            ),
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
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')
                    ->ignore($user->id),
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

        $attributes = [
            'name' => $validated['name'],
            'email' => mb_strtolower(
                trim($validated['email'])
            ),
            'role' => $validated['role'],
        ];

        if (array_key_exists('active', $validated)) {
            $attributes['active'] = (
                (bool) $validated['active']
            );
        }

        if (
            array_key_exists('password', $validated)
            && $validated['password'] !== null
        ) {
            $attributes['password'] = Hash::make(
                $validated['password']
            );
        }

        $user->update($attributes);

        /*
         * Toute modification sensible invalide les sessions existantes.
         * Cela évite qu'un ancien appareil conserve des droits ou un accès
         * après changement de mot de passe, de rôle ou désactivation.
         */
        if (
            $passwordChanged
            || $deactivated
            || $roleChanged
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
