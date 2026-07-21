<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Reservation;
use App\Models\StockItem;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

class StockService
{
    public function recordMovement(
        $stockItemId,
        $quantity,
        $type,
        $reason,
        $employeeId,
        $reservationId = null,
        $notes = '',
        int $salonId
    ) {
        return DB::transaction(function () use (
            $stockItemId,
            $quantity,
            $type,
            $reason,
            $employeeId,
            $reservationId,
            $notes,
            $salonId
        ) {
            $stockItem = StockItem::query()
                ->where('salon_id', $salonId)
                ->lockForUpdate()
                ->findOrFail($stockItemId);

            if ($employeeId) {
                Employee::query()->where('salon_id', $salonId)->findOrFail($employeeId);
            }

            if ($reservationId) {
                Reservation::query()->where('salon_id', $salonId)->findOrFail($reservationId);
            }

            if ($type === 'in') {
                $stockItem->increment('current_stock', abs($quantity));
            } else {
                $stockItem->decrement('current_stock', abs($quantity));
            }

            return StockMovement::create([
                'salon_id' => $salonId,
                'stock_item_id' => $stockItemId,
                'quantity' => $quantity,
                'type' => $type,
                'reason' => $reason,
                'employee_id' => $employeeId,
                'reservation_id' => $reservationId,
                'notes' => $notes,
            ]);
        });
    }
}
