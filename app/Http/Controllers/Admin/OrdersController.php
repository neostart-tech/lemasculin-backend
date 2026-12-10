<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use App\Support\Api;
use App\Support\Fr;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class OrdersController extends Controller
{
    private const NEXT = ['paid' => 'ready', 'ready' => 'completed', 'pending_payment' => 'cancelled', 'payment_failed' => 'cancelled'];

    public function __construct(private OrderService $orders) {}

    public function index(Request $request)
    {
        $q = Order::query()->with(['lines', 'staff', 'invoice'])->orderByDesc('id');
        if ($this->employee($request)) {
            $q->where('staff_id', $request->user()->id);
        }
        if (in_array($s = $request->query('status'), ['pending_payment', 'payment_failed', 'paid', 'ready', 'completed', 'cancelled'], true)) {
            $q->where('status', $s);
        }
        if ($request->query('assignment') === 'unassigned' || Api::bool($request->query('unassigned'))) {
            $q->whereNull('staff_id')->whereIn('status', ['paid', 'ready']);
        }
        if (is_string($term = $request->query('search')) && trim($term) !== '') {
            $like = Api::like($term);
            $phone = Api::like(Api::phone($term));
            $q->where(fn ($w) => $w->where('number', 'like', $like)->orWhere('client_name', 'like', $like)->orWhere('client_phone', 'like', $phone));
        }

        $view = $this->view($request);

        return response()->json(Api::paginate($q, $request, fn ($o) => $this->orders->serialize($o, $view)));
    }

    public function show(Request $request, int $id)
    {
        return response()->json($this->orders->serialize($this->find($request, $id), $this->view($request)));
    }

    public function update(Request $request, int $id)
    {
        $data = Fr::validate($request, ['staff_id' => ['present', 'nullable', 'integer']]);
        $order = Order::findOrFail($id);
        if (! in_array($order->status, ['paid', 'ready'], true)) {
            throw ValidationException::withMessages(['staff_id' => ['On attribue une commande une fois payée, tant qu’elle n’est pas remise.']]);
        }
        if ($data['staff_id'] !== null && ! User::whereKey($data['staff_id'])->whereIn('role', ['admin', 'employee'])->where('active', true)->exists()) {
            throw ValidationException::withMessages(['staff_id' => ['Cette personne n’existe plus dans l’équipe.']]);
        }
        $order->forceFill(['staff_id' => $data['staff_id']])->save();

        return response()->json($this->orders->serialize($order->refresh(), 'admin'));
    }

    public function status(Request $request, int $id)
    {
        $data = Fr::validate($request, ['status' => ['required', 'in:ready,completed,cancelled']]);
        $order = $this->find($request, $id);
        if ($this->employee($request) && $data['status'] === 'cancelled') {
            return response()->json(['message' => 'Seul le gérant peut annuler une commande.'], 403);
        }
        if ((self::NEXT[$order->status] ?? null) !== $data['status']) {
            throw ValidationException::withMessages(['status' => ['Cette étape n’est pas possible pour cette commande.']]);
        }
        if ($data['status'] === 'cancelled') {
            $order = $this->orders->cancel($order);
        } else {
            $order->forceFill(['status' => $data['status']])->save();
        }

        return response()->json($this->orders->serialize($order->refresh(), $this->view($request)));
    }

    private function employee(Request $r): bool
    {
        return $r->user()->role === 'employee';
    }

    private function view(Request $r): string
    {
        return $this->employee($r) ? 'employee' : 'admin';
    }

    /** 404 si absente ; 403 si un employé n'en est pas chargé. */
    private function find(Request $request, int $id): Order
    {
        $order = Order::findOrFail($id);
        if ($this->employee($request) && $order->staff_id !== $request->user()->id) {
            abort(403, 'Cette commande ne vous est pas attribuée.');
        }

        return $order;
    }
}
