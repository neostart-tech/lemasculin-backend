<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use App\Services\CurrentSalon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly CurrentSalon $currentSalon)
    {
    }
    /**
     * Authenticate a user and return a token.
     */
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required',
            'password' => 'required',
            'device_name' => 'required'
        ]);

        $salon = $this->currentSalon->get();
        $login = $request->email;
        $user = null;

        if (filter_var($login, FILTER_VALIDATE_EMAIL)) {
            $user = User::where('salon_id', $salon->id)->where('email', $login)->first();
        } else {
            // C'est potentiellement un téléphone, cherchons le client
            $client = \App\Models\Client::where('salon_id', $salon->id)->where('phone', $login)->first();
            
            if ($client && $client->user_id) {
                $user = User::find($client->user_id);
            } else if ($client && !$client->user_id) {
                // Création à la volée de l'utilisateur
                $user = User::create([
                    'salon_id' => $salon->id,
                    'name' => $client->first_name . ' ' . $client->last_name,
                    'email' => $client->email ?? ($login . '@lemasculin.tg'),
                    'password' => Hash::make($login),
                    'role' => 'client'
                ]);
                $client->user_id = $user->id;
                $client->save();
            } else {
                $user = User::where('salon_id', $salon->id)->where('email', $login)->first();
            }
        }

        if (!$user || !Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Identifiants incorrects.'],
            ]);
        }

        return response()->json([
            'token' => $user->createToken($request->device_name)->plainTextToken,
            'user' => $user
        ]);
    }

    /**
     * Terminate the user's session.
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Token deleted successfully.']);
    }

    /**
     * Get the currently authenticated user with their profile.
     */
    public function me(Request $request)
    {
        return response()->json($request->user()->load('employee'));
    }

    /**
     * Send password reset link
     */
    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        $salon = $this->currentSalon->get();
        $user = User::where('salon_id', $salon->id)->where('email', $request->email)->first();
        
        if (!$user) {
            return response()->json(['message' => 'Lien envoyé si le compte existe.']);
        }
        
        $token = \Illuminate\Support\Str::random(60);
        \Illuminate\Support\Facades\DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => \Illuminate\Support\Facades\Hash::make($token), 'created_at' => now()]
        );
        
        $link = "http://localhost:3000/reinitialiser-mot-de-passe?token={$token}&email=" . urlencode($user->email);
        
        // Log pour le mode développement sans serveur mail
        \Illuminate\Support\Facades\Log::info("LIEN DE REINITIALISATION LE MASCULIN: " . $link);
        
        return response()->json([
            'message' => 'Lien de réinitialisation envoyé avec succès.',
            'test_link' => $link // Seulement pour l'environnement local
        ]);
    }

    /**
     * Reset password
     */
    public function resetPassword(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'token' => 'required',
            'password' => 'required|min:4'
        ]);

        $record = \Illuminate\Support\Facades\DB::table('password_reset_tokens')->where('email', $request->email)->first();
        
        if (!$record || !\Illuminate\Support\Facades\Hash::check($request->token, $record->token)) {
            return response()->json(['message' => 'Lien expiré ou invalide.'], 400);
        }

        $user = User::where('email', $request->email)->first();
        if ($user) {
            $user->password = \Illuminate\Support\Facades\Hash::make($request->password);
            $user->save();
        }

        \Illuminate\Support\Facades\DB::table('password_reset_tokens')->where('email', $request->email)->delete();

        return response()->json(['message' => 'Mot de passe mis à jour avec succès !']);
    }
}
