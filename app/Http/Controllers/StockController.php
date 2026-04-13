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
        $item = StockItem::create($request->validated());
        return response()->json($item, 201);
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
