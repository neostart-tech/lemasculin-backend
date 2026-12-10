<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeliveryZone;
use App\Models\SiteSetting;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Réglages : infos du site, seuils des badges clients, zones de livraison (lecture : équipe ; écriture : gérant). */
class SettingsController extends Controller
{
    public static function site(): array
    {
        $v = SiteSetting::find('site')?->value ?? [];
        $s = $v['social'] ?? [];

        return [
            'address' => (string) ($v['address'] ?? ''), 'short_address' => (string) ($v['short_address'] ?? ''),
            'phone' => (string) ($v['phone'] ?? ''), 'whatsapp_phone' => (string) ($v['whatsapp_phone'] ?? ''),
            'social' => ['facebook' => (string) ($s['facebook'] ?? ''), 'instagram' => (string) ($s['instagram'] ?? ''), 'tiktok' => (string) ($s['tiktok'] ?? '')],
        ];
    }

    public function siteShow(): JsonResponse
    {
        return response()->json(self::site());
    }

    public function siteUpdate(Request $request): JsonResponse
    {
        $d = Fr::validate($request, [
            'address' => ['required', 'string', 'max:200'],
            'short_address' => ['required', 'string', 'max:80'],
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s.\-()]{6,}$/'],
            'whatsapp_phone' => ['required', 'string', 'max:30', 'regex:/^\+?[\d\s.\-()]{6,}$/'],
            'social' => ['nullable', 'array'],
            'social.facebook' => ['nullable', 'url:http,https', 'max:255'],
            'social.instagram' => ['nullable', 'url:http,https', 'max:255'],
            'social.tiktok' => ['nullable', 'url:http,https', 'max:255'],
        ], [
            'address.required' => 'Indiquez l’adresse complète.', 'short_address.required' => 'Indiquez l’adresse courte.',
            'phone.required' => 'Indiquez le numéro de téléphone.', 'whatsapp_phone.required' => 'Indiquez le numéro WhatsApp.',
            'phone.regex' => 'Ce numéro n’est pas valide. Exemple : +228 91 49 46 50.',
            'whatsapp_phone.regex' => 'Ce numéro n’est pas valide. Exemple : +228 91 49 46 50.',
        ]);
        $value = [
            'address' => $d['address'], 'short_address' => $d['short_address'], 'phone' => $d['phone'], 'whatsapp_phone' => $d['whatsapp_phone'],
            'social' => [
                'facebook' => (string) ($d['social']['facebook'] ?? ''), 'instagram' => (string) ($d['social']['instagram'] ?? ''),
                'tiktok' => (string) ($d['social']['tiktok'] ?? ''),
            ],
        ];
        SiteSetting::updateOrCreate(['key' => 'site'], ['value' => $value]);

        return response()->json(self::site());
    }

    public static function badges(): array
    {
        $v = SiteSetting::find('client_badges')?->value ?? [];

        return ['loyal_min_visits' => (int) ($v['loyal_min_visits'] ?? 5), 'vip_min_visits' => (int) ($v['vip_min_visits'] ?? 10)];
    }

    public function badgesShow(): JsonResponse
    {
        return response()->json(self::badges());
    }

    public function badgesUpdate(Request $request): JsonResponse
    {
        $d = Fr::validate($request, [
            'loyal_min_visits' => ['required', 'integer', 'between:1,999'],
            'vip_min_visits' => ['required', 'integer', 'between:1,999', 'gt:loyal_min_visits'],
        ], ['vip_min_visits.gt' => 'Le seuil VIP doit être supérieur à celui de « Fidèle ».']);
        SiteSetting::updateOrCreate(['key' => 'client_badges'], ['value' => ['loyal_min_visits' => (int) $d['loyal_min_visits'], 'vip_min_visits' => (int) $d['vip_min_visits']]]);

        return response()->json(self::badges());
    }

    public static function zones(): array
    {
        return DeliveryZone::orderBy('position')->orderBy('id')->get()
            ->map(fn ($z) => ['id' => $z->id, 'name' => $z->name, 'fee' => (int) $z->fee, 'delay' => (string) $z->delay])->all();
    }

    public function zonesShow(): JsonResponse
    {
        return response()->json(['data' => self::zones()]);
    }

    /** PUT : remplace toute la liste. Les zones absentes sont supprimées (les commandes gardent leur copie). */
    public function zonesUpdate(Request $request): JsonResponse
    {
        $d = Fr::validate($request, [
            'zones' => ['present', 'array', 'max:30'],
            'zones.*.id' => ['nullable', 'integer'],
            'zones.*.name' => ['required', 'string', 'max:60'],
            'zones.*.fee' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'zones.*.delay' => ['nullable', 'string', 'max:60'],
        ], ['zones.*.name.required' => 'Donnez un nom à cette zone.', 'zones.*.fee.required' => 'Indiquez les frais en FCFA (0 si la livraison est offerte).']);

        $seen = [];
        $existing = DeliveryZone::pluck('id')->all();
        foreach ($d['zones'] as $i => $z) {
            $key = mb_strtolower(trim($z['name']));
            if (isset($seen[$key])) {
                throw ValidationException::withMessages(["zones.$i.name" => ['Cette zone existe déjà.']]);
            }
            $seen[$key] = true;
            if (! empty($z['id']) && ! in_array((int) $z['id'], $existing, true)) {
                throw ValidationException::withMessages(["zones.$i.id" => ['Cette zone n’existe plus. Rechargez la page.']]);
            }
        }

        DB::transaction(function () use ($d) {
            $keep = [];
            foreach ($d['zones'] as $i => $z) {
                $attrs = ['name' => $z['name'], 'fee' => (int) round((float) $z['fee']), 'delay' => (string) ($z['delay'] ?? ''), 'position' => $i];
                $zone = ! empty($z['id']) ? tap(DeliveryZone::findOrFail($z['id']))->update($attrs) : DeliveryZone::create($attrs);
                $keep[] = $zone->id;
            }
            DeliveryZone::whereNotIn('id', $keep)->delete();
        });

        return response()->json(['data' => self::zones()]);
    }
}
