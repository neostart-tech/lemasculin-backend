<?php

namespace App\Observers;

use App\Models\StockItem;
use App\Models\Alert;

class StockItemObserver
{
    /**
     * Handle the StockItem "updated" event.
     */
    public function updated(StockItem $stockItem): void
    {
        if ($stockItem->isDirty('current_stock') && $stockItem->current_stock <= $stockItem->min_stock) {
            Alert::create([
                'salon_id' => $stockItem->salon_id,
                'type' => 'stock',
                'severity' => 'warning',
                'title' => 'Low Stock Warning',
                'message' => "Stock for item '{$stockItem->name}' is low: remaining {$stockItem->current_stock} {$stockItem->unit}.",
                'is_actionable' => true,
                'data' => ['stock_item_id' => $stockItem->id]
            ]);
        }
    }
}
