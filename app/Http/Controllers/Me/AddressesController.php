<?php

namespace App\Http\Controllers\Me;

use App\Http\Controllers\Controller;
use App\Models\Address;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AddressesController extends Controller
{
    private const MAX = 5;

    public function index(Request $request)
    {
        return response()->json(Address::where('user_id', $request->user()->id)->orderByDesc('is_default')->orderBy('id')->get()->map(fn ($a) => $this->out($a))->all());
    }

    public function store(Request $request)
    {
        $data = $this->data($request);
        $uid = $request->user()->id;
        $address = DB::transaction(function () use ($uid, $data) {
            $count = Address::where('user_id', $uid)->lockForUpdate()->count();
            if ($count >= self::MAX) {
                throw ValidationException::withMessages(['label' => ['Vous pouvez enregistrer '.self::MAX.' adresses au maximum.']]);
            }
            $default = $data['is_default'] || $count === 0;
            if ($default) {
                Address::where('user_id', $uid)->update(['is_default' => false]);
            }

            return Address::create([...$data, 'user_id' => $uid, 'is_default' => $default]);
        });

        return response()->json($this->out($address), 201);
    }

    public function update(Request $request, int $id)
    {
        $data = $this->data($request);
        $uid = $request->user()->id;
        $address = Address::where('user_id', $uid)->findOrFail($id);
        DB::transaction(function () use ($address, $data, $uid) {
            if ($data['is_default']) {
                Address::where('user_id', $uid)->where('id', '!=', $address->id)->update(['is_default' => false]);
            } elseif ($address->is_default) {
                $data['is_default'] = true; // il faut toujours une adresse par défaut : on en choisit une autre en modifiant celle-là
            }
            $address->update($data);
        });

        return response()->json($this->out($address->refresh()));
    }

    public function destroy(Request $request, int $id)
    {
        $uid = $request->user()->id;
        $address = Address::where('user_id', $uid)->findOrFail($id);
        DB::transaction(function () use ($address, $uid) {
            $wasDefault = $address->is_default;
            $address->delete();
            if ($wasDefault) {
                Address::where('user_id', $uid)->orderBy('id')->first()?->update(['is_default' => true]);
            }
        });

        return response()->noContent();
    }

    private function data(Request $request): array
    {
        $request->merge(['phone' => Api::phone($request->input('phone'))]);
        $d = Fr::validate($request, [
            'label' => ['nullable', 'string', 'max:40'],
            'recipient' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'regex:/^\+?\d{8,15}$/'],
            'city' => ['required', 'string', 'max:80'],
            'district' => ['required', 'string', 'max:80'],
            'details' => ['required', 'string', 'max:200'],
            'is_default' => ['nullable'],
        ], ['phone.regex' => 'Ce numéro n’est pas valide.', 'details.required' => 'Donnez un repère pour le livreur.']);
        $d['label'] = trim((string) ($d['label'] ?? ''));
        $d['is_default'] = Api::bool($d['is_default'] ?? null);

        return $d;
    }

    private function out(Address $a): array
    {
        return ['id' => $a->id, 'label' => $a->label, 'recipient' => $a->recipient, 'phone' => $a->phone, 'city' => $a->city,
            'district' => $a->district, 'details' => (string) $a->details, 'is_default' => (bool) $a->is_default];
    }
}
