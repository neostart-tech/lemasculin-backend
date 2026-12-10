<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\User;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Équipe (gérant + employés), gérant seulement. Jamais les clients.
 * Suppression : définitive (les passages gardent staff_name, les FK passent à null) ; ses jetons sont révoqués.
 */
class UsersController extends Controller
{
    private const LAST_ADMIN = 'Il doit rester au moins un gérant.';

    public function index(Request $request): JsonResponse
    {
        $q = User::whereIn('role', ['admin', 'employee'])->with('services:id')->orderByRaw("case role when 'admin' then 0 else 1 end")->orderBy('name');

        return response()->json(Api::paginate($q, $request, fn ($u) => self::present($u), [], 100, 100));
    }

    public function store(Request $request): JsonResponse
    {
        $d = $this->validated($request, null);
        $user = DB::transaction(function () use ($d) {
            $user = User::create([
                'name' => $d['name'], 'email' => $d['email'], 'role' => $d['role'], 'job_title' => $d['job_title'] ?? null,
                'password' => $d['password'], 'active' => true,
            ]);
            $user->services()->sync($d['service_ids'] ?? []);

            return $user;
        });

        return response()->json(self::present($user->load('services:id')), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $user = User::whereIn('role', ['admin', 'employee'])->findOrFail($id);
        $d = $this->validated($request, $user);
        $me = $request->user();

        $newRole = $d['role'] ?? $user->role;
        $newActive = array_key_exists('active', $d) ? (bool) $d['active'] : (bool) $user->active;
        if ($user->id === $me->id && ($newRole !== $user->role || ! $newActive)) {
            $field = $newRole !== $user->role ? 'role' : 'active';
            $msg = $field === 'role' ? 'Vous ne pouvez pas changer votre propre rôle.' : 'Vous ne pouvez pas désactiver votre propre compte.';
            throw ValidationException::withMessages([$field => [$msg]]);
        }
        if ($user->role === 'admin' && ($newRole !== 'admin' || ! $newActive) && $this->otherActiveAdmins($user) === 0) {
            throw ValidationException::withMessages([$newRole !== 'admin' ? 'role' : 'active' => [self::LAST_ADMIN]]);
        }

        DB::transaction(function () use ($user, $d) {
            $fill = collect($d)->only(['name', 'email', 'role', 'job_title', 'active'])->all();
            if (! empty($d['password'])) {
                $fill['password'] = $d['password'];
            }
            $user->update($fill);
            if (array_key_exists('service_ids', $d)) {
                $user->services()->sync($d['service_ids']);
            }
            if (! empty($d['password']) || ($fill['active'] ?? true) === false) {
                $user->tokens()->delete();
            }
        });

        return response()->json(self::present($user->fresh()->load('services:id')));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = User::whereIn('role', ['admin', 'employee'])->findOrFail($id);
        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages(['id' => ['Vous ne pouvez pas supprimer votre propre compte.']]);
        }
        if ($user->role === 'admin' && $this->otherActiveAdmins($user) === 0) {
            throw ValidationException::withMessages(['id' => [self::LAST_ADMIN]]);
        }
        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $user->delete();
        });

        return response()->json(null, 204);
    }

    private function otherActiveAdmins(User $user): int
    {
        return User::where('role', 'admin')->where('active', true)->where('id', '!=', $user->id)->count();
    }

    private function validated(Request $request, ?User $user): array
    {
        $isNew = $user === null;
        $p = $isNew ? 'required' : 'sometimes';
        if ($request->has('email')) {
            $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        }
        if (! $request->filled('password')) {
            $request->request->remove('password'); // vide à la modification = inchangé
        }
        if ($request->has('job_title') && trim((string) $request->input('job_title')) === '') {
            $request->merge(['job_title' => null]);
        }
        $rules = [
            'name' => [$p, 'string', 'min:2', 'max:80'],
            'email' => [$p, 'string', 'email', 'max:120', Rule::unique('users', 'email')->ignore($user?->id)],
            'role' => [$p, Rule::in(['admin', 'employee'])],
            'job_title' => ['nullable', 'string', 'max:60'],
            'service_ids' => ['sometimes', 'array', 'max:200'],
            'service_ids.*' => ['integer', 'distinct', Rule::exists('services', 'id')],
            'password' => [$isNew ? 'required' : 'sometimes', 'string', 'min:8', 'max:72'],
            'active' => ['sometimes', 'boolean'],
        ];
        $d = Fr::validate($request, $rules, [
            'name.min' => 'Ce nom est trop court.', 'name.max' => 'Ce nom est trop long (80 caractères au maximum).',
            'email.email' => 'Cette adresse e-mail n’est pas valide.', 'email.unique' => 'Cette adresse e-mail est déjà utilisée.',
            'email.required' => 'Indiquez l’adresse e-mail.', 'name.required' => 'Indiquez le nom.',
            'role.in' => 'Choisissez un rôle.', 'role.required' => 'Choisissez un rôle.',
            'password.required' => 'Choisissez un mot de passe.', 'password.min' => 'Au moins 8 caractères.', 'password.max' => 'Au plus 72 caractères.',
            'job_title.max' => 'Au plus 60 caractères.', 'service_ids.*.exists' => 'Un des soins choisis n’existe plus.',
        ]);
        if (isset($d['service_ids'])) {
            $d['service_ids'] = array_values(array_unique(array_map('intval', $d['service_ids'])));
        }

        return $d;
    }

    public static function present(User $u): array
    {
        return [
            'id' => $u->id, 'name' => $u->name, 'email' => (string) $u->email, 'role' => $u->role,
            'job_title' => (string) $u->job_title,
            'service_ids' => $u->services->pluck('id')->sort()->values()->all(),
        ];
    }
}
