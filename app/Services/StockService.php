<?php

namespace App\Services;

use App\Models\StockItem;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

class StockService
{
    /**
     * Update stock level and record movement.
     */
    public function recordMovement($stockItemId, $quantity, $type, $reason, $employeeId, $reservationId = null, $notes = '')
    {
        return DB::transaction(function () use ($stockItemId, $quantity, $type, $reason, $employeeId, $reservationId, $notes) {
            $stockItem = StockItem::findOrFail($stockItemId);
            
            // Adjust current stock based on movement type
            if ($type === 'in') {
                $stockItem->increment('current_stock', abs($quantity));
            } else {
                $stockItem->decrement('current_stock', abs($quantity));
            }

            return StockMovement::create([
                'stock_item_id' => $stockItemId,
                'quantity' => $quantity,
                'type' => $type,
                'reason' => $reason,
                'employee_id' => $employeeId,
                'reservation_id' => $reservationId,
                'notes' => $notes
            ]);
        });
    }
}
