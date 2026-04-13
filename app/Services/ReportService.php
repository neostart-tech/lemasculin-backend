<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Payment;
use App\Models\Report;
use Carbon\Carbon;

class ReportService
{
    /**
     * Generate a revenue report for a date range.
     */
    public function generateRevenueReport($startDate, $endDate, $userId)
    {
        $totalRevenue = Payment::where('status', 'paid')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->sum('amount');

        $content = [
            'total_revenue' => $totalRevenue,
            'period' => $startDate . ' to ' . $endDate,
            'generated_at' => now()->toDateTimeString()
        ];

        return Report::create([
            'type' => 'revenue',
            'title' => "Revenue Report for {$startDate} - {$endDate}",
            'content' => $content,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'generated_by' => $userId
        ]);
    }
}
