<?php

namespace App\Services;

use App\Models\Client;
use App\Models\User;
use App\Support\Api;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** Comptes en ligne (utilisateurs de rôle client) vus par le gérant. */
class AccountService
{
    public function serialize(User $u): array
    {
        return [
            'id' => $u->id, 'name' => $u->name, 'email' => (string) $u->email, 'phone' => (string) $u->phone,
            'active' => (bool) $u->active, 'created_at' => Api::iso($u->created_at),
        ];
    }

    public function serializeRow(User $u, ?Client $client = null): array
    {
        $client ??= $u->client_id ? Client::find($u->client_id) : null;

        return $this->serialize($u) + ['client_id' => $client?->id, 'client_name' => $client?->name ?? ''];
    }

    /** {linked, pending} : comptes reliés à la fiche, et comptes non reliés qui ont le même numéro. */
    public function forClient(Client $client): array
    {
        $linked = User::where('role', 'client')->where('client_id', $client->id)->orderBy('id')->get();
        $phone = Api::phone($client->phone);
        $pending = $phone === '' ? collect() : User::where('role', 'client')->whereNull('client_id')->where('phone', $phone)->orderBy('id')->get();

        return ['linked' => $linked->map(fn ($u) => $this->serialize($u))->all(), 'pending' => $pending->map(fn ($u) => $this->serialize($u))->all()];
    }

    /** Envoie le lien de réinitialisation par e-mail (jamais renvoyé dans la réponse). Faux si pas d'e-mail. */
    public function sendReset(User $u): bool
    {
        if (! $u->email) {
            return false;
        }
        $token = Str::random(60);
        DB::table('password_reset_tokens')->updateOrInsert(['email' => $u->email], ['token' => Hash::make($token), 'created_at' => now()]);
        $link = rtrim(config('app.frontend_url'), '/').'/reinitialiser-mot-de-passe?token='.$token.'&email='.urlencode($u->email);
        try {
            Mail::raw("Bonjour,\n\nLe salon vous envoie ce lien pour choisir un nouveau mot de passe (valable 60 minutes) :\n{$link}\n\nSi vous n'êtes pas à l'origine de cette demande, ignorez ce message.\n\nLe Masculin", fn ($m) => $m->to($u->email)->subject('Réinitialisation de votre mot de passe'));
        } catch (\Throwable $e) {
            report($e);
        }

        return true;
    }
}
