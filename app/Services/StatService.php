<?php

namespace App\Services;

use App\Models\Reservation;
use App\Models\Payment;
use App\Models\Client;
use Carbon\Carbon;

class StatService
{
    /**
     * Get summary statistics for dashboard display.
     */
    public function getDashboardSummary()
    {
        $today = Carbon::today();
        return [
            'today_reservations' => Reservation::whereDate('scheduled_at', $today)->count(),
            'today_revenue' => Payment::whereDate('created_at', $today)->where('status', 'paid')->sum('amount'),
            'total_clients' => Client::count(),
            'active_subscriptions' => \App\Models\Subscription::where('status', 'active')->count(),
            'period' => $today->toFormattedDateString()
        ];
    }
}
