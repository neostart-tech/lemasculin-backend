<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\User;
use App\Services\SlotService;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ReservationController extends Controller
{
    public const STATUSES = ['pending', 'confirmed', 'completed', 'cancelled', 'no_show'];
    private const TODAY_ONLY = 'Vous ne voyez que les rendez-vous d’aujourd’hui. Les autres jours sont réservés au gérant.';

    /** Changements de statut permis (un rendez-vous terminé ou une absence ne se rouvrent pas ; seul le gérant rouvre un annulé). */
    private const TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled', 'completed', 'no_show'],
        'confirmed' => ['pending', 'completed', 'cancelled', 'no_show'],
        'cancelled' => [],
        'completed' => [],
        'no_show' => [],
    ];

    public static function present(Reservation $r): array
    {
        return [
            'id' => $r->id, 'service_id' => $r->service_id, 'service_name' => $r->service_name, 'nom' => $r->nom, 'tel' => $r->tel,
            'scheduled_at' => Carbon::parse($r->scheduled_at)->format('Y-m-d H:i:s'), 'total_price' => Api::money($r->total_price),
            'status' => $r->status, 'note' => $r->note, 'created_at' => Api::iso($r->created_at), 'promo_code' => $r->promo_code,
            'duration_minutes' => $r->duration_minutes, 'staff_id' => $r->staff_id, 'staff_name' => $r->staff?->name,
        ];
    }

    private function isToday(Reservation $r): bool
    {
        return Carbon::parse($r->scheduled_at)->isToday();
    }

    private function visible(Request $request, Reservation $r): void
    {
        if ($request->user()->role !== 'admin' && ! $this->isToday($r)) {
            abort(response()->json(['message' => self::TODAY_ONLY], 403));
        }
    }

    public function index(Request $request): JsonResponse
    {
        $admin = $request->user()->role === 'admin';
        $q = Reservation::with('staff');
        $today = now()->format('Y-m-d');
        $from = $admin ? $request->query('from') : $today;
        $to = $admin ? $request->query('to') : $today;
        if ($from && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $q->where('scheduled_at', '>=', "$from 00:00:00");
        }
        if ($to && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $q->where('scheduled_at', '<=', "$to 23:59:59");
        }
        if (in_array($request->query('status'), self::STATUSES, true)) {
            $q->where('status', $request->query('status'));
        }
        if ($sid = (int) $request->query('service_id')) {
            $q->where('service_id', $sid);
        }
        if ($term = trim((string) $request->query('search', ''))) {
            $digits = preg_replace('/\D/', '', $term);
            $q->where(function ($w) use ($term, $digits) {
                $w->where('nom', 'like', Api::like($term))->orWhere('service_name', 'like', Api::like($term));
                if (strlen($digits) >= 3) {
                    $w->orWhere('tel', 'like', Api::like($digits));
                }
            });
        }
        $dir = $request->query('order') === 'desc' ? 'desc' : 'asc';
        $q->orderBy('scheduled_at', $dir)->orderBy('id', $dir);

        return response()->json(Api::paginate($q, $request, fn ($r) => self::present($r), [], 10, 100));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $r = Reservation::with('staff')->findOrFail($id);
        $this->visible($request, $r);

        return response()->json(self::present($r));
    }

    /** Coiffeur affecté : un membre actif de l'équipe ; l'employé ne peut s'affecter que lui-même. */
    private function staffId(Request $request, $staffId): ?int
    {
        if ($staffId === null) {
            return null;
        }
        $staffId = (int) $staffId;
        if ($request->user()->role !== 'admin' && $staffId !== $request->user()->id) {
            abort(response()->json(['message' => 'Seul le gérant peut affecter un rendez-vous à une autre personne.'], 403));
        }
        if (! User::where('id', $staffId)->where('active', true)->whereIn('role', ['admin', 'employee'])->exists()) {
            throw ValidationException::withMessages(['staff_id' => ['Ce coiffeur n’existe plus.']]);
        }

        return $staffId;
    }

    public function store(Request $request): JsonResponse
    {
        $d = Fr::validate($request, [
            'service_id' => ['required', 'integer', 'exists:services,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'nom' => ['required', 'string', 'max:100'],
            'tel' => ['required', 'string', 'max:30'],
            'note' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'in:'.implode(',', self::STATUSES)],
            'staff_id' => ['nullable', 'integer'],
        ], ['service_id.required' => 'Choisissez un soin.', 'service_id.exists' => 'Ce soin n’existe plus. Choisissez-en un autre.', 'nom.required' => 'Indiquez le nom du client.', 'tel.required' => 'Indiquez un numéro de téléphone.']);

        $tel = Api::phone($d['tel']);
        if (strlen($tel) < 8 || strlen($tel) > 20) {
            throw ValidationException::withMessages(['tel' => ['Ce numéro n’est pas valide. Exemple : +228 90 00 00 00.']]);
        }
        $staff = $this->staffId($request, $d['staff_id'] ?? null);
        $service = Service::findOrFail($d['service_id']);

        // L'équipe garde la main : pas de contrôle des horaires ni des chevauchements (le front avertit seulement).
        $r = Reservation::create([
            'service_id' => $service->id, 'service_ids' => [$service->id], 'service_name' => $service->name,
            'nom' => $d['nom'], 'tel' => $tel, 'scheduled_at' => "{$d['date']} {$d['time']}:00",
            'duration_minutes' => $service->duration_minutes, 'total_price' => $service->price,
            'status' => $d['status'] ?? 'confirmed', 'note' => $d['note'] ?? null, 'staff_id' => $staff,
        ]);

        return response()->json(self::present($r->load('staff')), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $r = Reservation::with('staff')->findOrFail($id);
        $this->visible($request, $r);
        $admin = $request->user()->role === 'admin';

        $d = Fr::validate($request, [
            'status' => ['sometimes', 'in:'.implode(',', self::STATUSES)],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'time' => ['sometimes', 'date_format:H:i'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'staff_id' => ['sometimes', 'nullable', 'integer'],
        ], ['status.in' => 'Ce statut n’existe pas.']);

        $current = Carbon::parse($r->scheduled_at);
        $date = $d['date'] ?? $current->format('Y-m-d');
        $time = $d['time'] ?? $current->format('H:i');
        $moves = isset($d['date']) || isset($d['time']);
        $status = $d['status'] ?? $r->status;

        if (isset($d['status']) && $d['status'] !== $r->status) {
            $allowed = self::TRANSITIONS[$r->status] ?? [];
            if ($admin && $r->status === 'cancelled') {
                $allowed = ['pending', 'confirmed'];
            }
            if (! in_array($d['status'], $allowed, true)) {
                throw ValidationException::withMessages(['status' => ['Ce changement de statut n’est pas possible.']]);
            }
        }
        if ($moves) {
            if (in_array($r->status, ['completed', 'cancelled', 'no_show'], true)) {
                throw ValidationException::withMessages(['date' => ['Ce rendez-vous est clos : on ne peut plus le déplacer.']]);
            }
            if (! $admin && $date !== now()->format('Y-m-d')) {
                throw ValidationException::withMessages(['date' => ['Seul le gérant peut déplacer un rendez-vous un autre jour.']]);
            }
        }
        // Rouvrir un rendez-vous annulé : le créneau doit être encore libre.
        if ($r->status === 'cancelled' && $status !== 'cancelled'
            && ! app(SlotService::class)->isFree($current, $r->duration_minutes ?: (int) config('booking.default_duration'), $r->id)) {
            throw ValidationException::withMessages(['status' => ['Ce créneau est maintenant pris : impossible de rouvrir ce rendez-vous.']]);
        }

        if ($moves) {
            $r->scheduled_at = "$date $time:00";
        }
        $r->status = $status;
        if (array_key_exists('note', $d)) {
            $r->note = $d['note'] !== null && trim($d['note']) !== '' ? trim($d['note']) : null;
        }
        if (array_key_exists('staff_id', $d)) {
            $r->staff_id = $this->staffId($request, $d['staff_id']);
        }
        $r->save();

        return response()->json(self::present($r->load('staff')));
    }
}
