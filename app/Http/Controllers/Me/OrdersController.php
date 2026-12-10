<?php

namespace App\Http\Controllers\Me;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use App\Support\Fr;
use Illuminate\Http\Request;

class OrdersController extends Controller
{
    private const METHODS = 'in:mixx,moov,xpress,card';

    public function __construct(private OrderService $orders) {}

    public function store(Request $request)
    {
        $data = Fr::validate($request, [
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:99'],
            'reception' => ['required', 'in:pickup,delivery'],
            'zone_id' => ['nullable', 'integer'],
            'address_id' => ['nullable', 'integer'],
            'delivery_date' => ['nullable', 'date_format:Y-m-d'],
            'delivery_time' => ['nullable', 'date_format:H:i'],
            'payment_method' => ['required', self::METHODS],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ], ['lines.required' => 'Votre panier est vide.', 'lines.min' => 'Votre panier est vide.']);

        [$order, $created] = $this->orders->create($request->user(), $data);

        return response()->json($this->orders->serialize($order->refresh()), $created ? 201 : 200);
    }

    public function index(Request $request)
    {
        $list = Order::where('user_id', $request->user()->id)->orderByDesc('id')->with(['lines', 'invoice'])->get();

        return response()->json($list->map(fn ($o) => $this->orders->serialize($o))->all());
    }

    public function show(Request $request, int $id)
    {
        return response()->json($this->orders->serialize($this->mine($request, $id)));
    }

    public function cancel(Request $request, int $id)
    {
        return response()->json($this->orders->serialize($this->orders->cancel($this->mine($request, $id))));
    }

    public function pay(Request $request, int $id)
    {
        $data = Fr::validate($request, ['payment_method' => ['required', self::METHODS]]);

        return response()->json($this->orders->serialize($this->orders->pay($this->mine($request, $id), $data['payment_method'])->refresh()));
    }

    private function mine(Request $request, int $id): Order
    {
        return Order::where('user_id', $request->user()->id)->findOrFail($id);
    }
}
