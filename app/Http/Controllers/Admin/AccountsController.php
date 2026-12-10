<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Services\AccountService;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Comptes en ligne des clients (gérant seulement). Aucun mot de passe n'est jamais affiché ni choisi ici. */
class AccountsController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    private function find(int $id): User
    {
        return User::where('role', 'client')->findOrFail($id);
    }

    public function index(Request $request): JsonResponse
    {
        $q = User::where('role', 'client')->with('client:id,name')->orderByDesc('created_at')->orderByDesc('id');

        return response()->json(Api::paginate($q, $request, fn ($u) => $this->accounts->serializeRow($u, $u->client), [], 100, 100));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $u = $this->find($id);
        $d = Fr::validate($request, ['active' => ['required', 'boolean']], ['active.required' => 'Indiquez si le compte est actif.']);
        $u->update(['active' => (bool) $d['active']]);
        if (! $u->active) {
            $u->tokens()->delete(); // coupe les connexions en cours
        }

        return response()->json($this->accounts->serializeRow($u->fresh()));
    }

    public function link(Request $request, int $id): JsonResponse
    {
        $u = $this->find($id);
        $d = Fr::validate($request, ['client_id' => ['required', 'integer']], ['client_id.required' => 'Choisissez la fiche client.']);
        $client = Client::find($d['client_id']) ?? abort(404, 'Ce client n’existe pas ou a été supprimé.');
        $u->update(['client_id' => $client->id]);

        return response()->json($this->accounts->serializeRow($u->fresh(), $client));
    }

    public function unlink(int $id): JsonResponse
    {
        $u = $this->find($id);
        $u->update(['client_id' => null]);

        return response()->json($this->accounts->serializeRow($u->fresh()));
    }

    public function passwordReset(int $id): JsonResponse
    {
        if (! $this->accounts->sendReset($this->find($id))) {
            return response()->json(['message' => 'Ce compte n’a pas d’adresse e-mail.', 'errors' => ['email' => ['Ce compte n’a pas d’adresse e-mail.']]], 422);
        }

        return response()->json(['message' => 'Un lien de réinitialisation vient d’être envoyé par e-mail.']);
    }
}
