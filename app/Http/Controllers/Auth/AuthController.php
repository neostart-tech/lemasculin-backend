<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Api;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const BAD = 'Adresse e-mail, numéro ou mot de passe incorrect.';

    public function login(Request $request)
    {
        $data = $request->validate([
            'email' => ['nullable', 'string', 'max:190', 'required_without:phone'],
            'phone' => ['nullable', 'string', 'max:40', 'required_without:email'],
            'password' => ['required', 'string', 'max:200'],
            'audience' => ['nullable', 'in:client,staff'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $user = null;
        if (! empty($data['email'])) {
            $user = User::where('email', mb_strtolower(trim($data['email'])))->first();
        }
        if (! $user && ! empty($data['phone'])) {
            $user = User::where('phone', Api::phone($data['phone']))->first();
        }

        // Même message pour : compte inconnu, mauvais mot de passe, compte désactivé, mauvaise page de connexion.
        $audience = $data['audience'] ?? null;
        $wrongDoor = $user && $audience && ($audience === 'staff') !== $user->isStaff();
        if (! $user || ! Hash::check($data['password'], $user->password) || ! $user->active || $wrongDoor) {
            throw ValidationException::withMessages([($data['phone'] ?? null) && empty($data['email']) ? 'phone' : 'email' => [self::BAD]]);
        }

        return response()->json(['token' => $user->createToken($data['device_name'] ?? 'web')->plainTextToken, 'user' => $user->toSession()]);
    }

    public function register(Request $request)
    {
        $request->merge(['phone' => Api::phone($request->input('phone')), 'email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'min:8', 'max:20', 'unique:users,phone'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:200', 'confirmed'],
        ]);

        $user = User::create([...$data, 'role' => 'client', 'active' => true]);

        return response()->json(['token' => $user->createToken('web')->plainTextToken, 'user' => $user->toSession()], 201);
    }

    public function me(Request $request)
    {
        if (! $request->user()->active) {
            return response()->json(['message' => 'Non authentifié.'], 401);
        }

        return response()->json($request->user()->toSession());
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Déconnecté.']);
    }

    public function forgotPassword(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190']]);
        $email = mb_strtolower(trim($data['email']));
        $user = User::where('email', $email)->where('active', true)->first();

        if ($user) {
            $token = Str::random(60);
            DB::table('password_reset_tokens')->updateOrInsert(['email' => $email], ['token' => Hash::make($token), 'created_at' => now()]);
            $link = rtrim(config('app.frontend_url'), '/').'/reinitialiser-mot-de-passe?token='.$token.'&email='.urlencode($email);
            try {
                Mail::raw("Bonjour,\n\nPour choisir un nouveau mot de passe, ouvrez ce lien (valable 60 minutes) :\n{$link}\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.\n\nLe Masculin", fn ($m) => $m->to($email)->subject('Réinitialisation de votre mot de passe'));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // Toujours la même réponse : on ne révèle pas si le compte existe (et jamais le lien).
        return response()->json(['message' => 'Si ce compte existe, un lien de réinitialisation vient d\'être envoyé.']);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'max:200', 'confirmed'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $record = DB::table('password_reset_tokens')->where('email', $email)->first();

        $valid = $record && Hash::check($data['token'], $record->token) && now()->diffInMinutes($record->created_at, true) <= 60;
        $user = $valid ? User::where('email', $email)->first() : null;
        if (! $user) {
            return response()->json(['message' => 'Ce lien est invalide ou a expiré.', 'errors' => ['password' => ['Ce lien est invalide ou a expiré. Refaites une demande.']]], 422);
        }

        $user->forceFill(['password' => $data['password']])->save();
        $user->tokens()->delete();
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return response()->json(['message' => 'Mot de passe mis à jour.']);
    }
}
