<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PublicMessageController extends Controller
{
    /** Message de contact ou inscription à la lettre (e-mail seul). Aucune donnée n'est renvoyée. */
    public function store(Request $request): JsonResponse
    {
        $kind = $request->input('kind') === 'newsletter' ? 'newsletter' : 'contact';
        $contact = $kind === 'contact';

        $data = $request->validate([
            'kind' => ['nullable', Rule::in(['contact', 'newsletter'])],
            'name' => [$contact ? 'required' : 'nullable', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^\+?[\d\s().-]{6,30}$/'],
            'subject' => ['nullable', 'string', 'max:120'],
            'message' => [$contact ? 'required' : 'nullable', 'string', $contact ? 'min:5' : 'min:0', 'max:2000'],
        ], [
            'name.required' => 'Écrivez votre nom.', 'name.max' => 'Au plus 80 caractères.',
            'email.required' => 'Écrivez votre adresse e-mail.', 'email.email' => 'Cette adresse e-mail n’est pas valide.', 'email.max' => 'Cette adresse e-mail n’est pas valide.',
            'phone.regex' => 'Ce numéro n’est pas valide. Exemple : +228 90 00 00 00.',
            'message.required' => 'Écrivez votre message.', 'message.min' => 'Écrivez votre message.', 'message.max' => 'Au plus 2000 caractères.',
        ]);

        $email = mb_strtolower(trim($data['email']));
        $ok = ['message' => $contact ? 'Merci, votre message a bien été envoyé.' : 'Merci, votre inscription est enregistrée.'];

        if (! $contact) {
            // Pas de doublon : on répond comme un succès sans créer de seconde ligne (rien n'indique si l'adresse existait).
            if (Message::where('kind', 'newsletter')->whereRaw('lower(email) = ?', [$email])->exists()) {
                return response()->json($ok, 200);
            }
            Message::create(['kind' => 'newsletter', 'email' => $email, 'status' => 'new', 'account_id' => auth('sanctum')->user()?->id]);

            return response()->json($ok, 201);
        }

        $message = trim(strip_tags((string) $data['message']));
        if (mb_strlen($message) < 5) {
            return response()->json(['message' => 'Vérifiez les champs signalés.', 'errors' => ['message' => ['Écrivez votre message.']]], 422);
        }
        Message::create([
            'kind' => 'contact', 'name' => trim(strip_tags($data['name'])), 'email' => $email,
            'phone' => ! empty($data['phone']) ? Api::phone($data['phone']) : '',
            'subject' => trim(strip_tags((string) ($data['subject'] ?? ''))), 'message' => $message,
            'status' => 'new', 'account_id' => auth('sanctum')->user()?->id,
        ]);

        return response()->json($ok, 201);
    }
}
