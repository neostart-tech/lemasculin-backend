<?php

namespace App\Http\Controllers;

use App\Http\Requests\Stock\StockMovementRequest;
use App\Http\Requests\Stock\StoreStockRequest;
use App\Models\StockItem;
use App\Services\CurrentSalon;
use App\Services\StockService;
use Illuminate\Http\Request;

class StockController extends Controller
{
    public function __construct(
        private readonly StockService $stockService,
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return StockItem::query()
            ->where('salon_id', $salon->id)
            ->orderBy('name')
            ->get();
    }

    public function store(StoreStockRequest $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $data = $request->validated();
        $data['salon_id'] = $salon->id;

        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('products', 'public');
            $data['image'] = url('storage/'.$path);
        }

        return response()->json(StockItem::create($data), 201);
    }

    public function update(StoreStockRequest $request, StockItem $stock)
    {
        $salon = $this->currentSalon->forRequest($request);
        abort_unless((int) $stock->salon_id === (int) $salon->id, 404);

        $data = $request->validated();
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('products', 'public');
            $data['image'] = url('storage/'.$path);
        }

        $stock->update($data);
        return response()->json($stock, 200);
    }

    public function destroy(Request $request, StockItem $stock)
    {
        $salon = $this->currentSalon->forRequest($request);
        abort_unless((int) $stock->salon_id === (int) $salon->id, 404);

        $stock->delete();
        return response()->json(null, 204);
    }

    public function move(StockMovementRequest $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $movement = $this->stockService->recordMovement(
            $request->stock_item_id,
            $request->quantity,
            $request->type,
            $request->reason,
            $request->employee_id,
            $request->reservation_id,
            $request->notes,
            $salon->id
        );

        return response()->json($movement, 201);
    }

    public function show(Request $request, StockItem $stock)
    {
        $salon = $this->currentSalon->forRequest($request);
        abort_unless((int) $stock->salon_id === (int) $salon->id, 404);

        return $stock->load('movements.employee');
    }
}
