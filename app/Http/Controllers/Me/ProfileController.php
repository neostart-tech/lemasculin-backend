<?php

namespace App\Http\Controllers\Me;

use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class ProfileController extends Controller
{
    public function update(Request $request)
    {
        $user = $request->user();
        $request->merge(['phone' => Api::phone($request->input('phone'))]);
        $data = Fr::validate($request, [
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'regex:/^\+?\d{8,15}$/', Rule::unique('users', 'phone')->ignore($user->id)],
        ], ['phone.regex' => 'Ce numéro n’est pas valide.', 'phone.unique' => 'Ce numéro est déjà utilisé par un autre compte.']);
        $user->update(['name' => trim($data['name']), 'phone' => $data['phone']]);

        return response()->json(['id' => $user->id, 'name' => $user->name, 'email' => (string) $user->email, 'phone' => (string) $user->phone,
            'client_id' => $user->client_id, 'created_at' => Api::iso($user->created_at)]);
    }

    public function password(Request $request)
    {
        $user = $request->user();
        $data = Fr::validate($request, [
            'current_password' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', 'min:8', 'max:200', 'confirmed'],
        ], ['password.confirmed' => 'Les deux mots de passe ne sont pas identiques.', 'password.min' => 'Votre mot de passe doit avoir au moins 8 caractères.']);
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['Ce mot de passe n’est pas le bon.']]);
        }
        $user->update(['password' => $data['password']]);
        // Les autres appareils doivent se reconnecter ; la session en cours reste ouverte.
        $current = $user->currentAccessToken();
        $user->tokens()->when($current instanceof PersonalAccessToken, fn ($q) => $q->where('id', '!=', $current->id))->delete();

        return response()->json(['message' => 'Mot de passe modifié.']);
    }
}
