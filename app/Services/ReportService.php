<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\Report;

class ReportService
{
    public function generateRevenueReport($startDate, $endDate, $userId, int $salonId)
    {
        $totalRevenue = Payment::query()
            ->where('salon_id', $salonId)
            ->where('status', 'paid')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->sum('amount');

        $content = [
            'total_revenue' => $totalRevenue,
            'period' => $startDate.' to '.$endDate,
            'generated_at' => now()->toDateTimeString(),
        ];

        return Report::create([
            'salon_id' => $salonId,
            'type' => 'revenue',
            'title' => "Revenue Report for {$startDate} - {$endDate}",
            'content' => $content,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'generated_by' => $userId,
        ]);
    }
}
