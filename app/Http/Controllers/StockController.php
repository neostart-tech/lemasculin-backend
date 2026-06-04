<?php

namespace App\Http\Controllers;

use App\Models\StockItem;
use App\Models\StockMovement;
use App\Http\Requests\Stock\StoreStockRequest;
use App\Http\Requests\Stock\StockMovementRequest;
use App\Services\StockService;
use Illuminate\Http\Request;

class StockController extends Controller
{
    private $stockService;

    public function __construct(StockService $stockService)
    {
        $this->stockService = $stockService;
    }

    /**
     * Display a listing of items in the inventory.
     */
    public function index()
    {
        return StockItem::orderBy('name')->get();
    }

    /**
     * Create a new tracking record for an item.
     */
    public function store(StoreStockRequest $request)
    {
        $data = $request->validated();
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('products', 'public');
            $data['image'] = url('storage/' . $path);
        }
        $item = StockItem::create($data);
        return response()->json($item, 201);
    }

    public function update(StoreStockRequest $request, StockItem $stock)
    {
        $data = $request->validated();
        if ($request->hasFile('image')) {
            $path = $request->file('image')->store('products', 'public');
            $data['image'] = url('storage/' . $path);
        }
        $stock->update($data);
        return response()->json($stock, 200);
    }

    public function destroy(StockItem $stock)
    {
        $stock->delete();
        return response()->json(null, 204);
    }

    /**
     * Record a movement (in/out) for an inventory item.
     */
    public function move(StockMovementRequest $request)
    {
        $movement = $this->stockService->recordMovement(
            $request->stock_item_id,
            $request->quantity,
            $request->type,
            $request->reason,
            $request->employee_id,
            $request->reservation_id,
            $request->notes
        );

        return response()->json($movement, 201);
    }

    /**
     * Display the specified stock item and its movement history.
     */
    public function show(StockItem $stock)
    {
        return $stock->load('movements.employee');
    }
}
