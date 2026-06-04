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
        
        // Data for Revenue Chart (Last 7 days)
        $chartData = [];
        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::today()->subDays($i);
            $revenue = Payment::whereDate('created_at', $date)->where('status', 'paid')->sum('amount');
            $chartData[] = [
                'label' => $date->locale('fr')->isoFormat('ddd'), // ex: lun, mar...
                'value' => (float) $revenue
            ];
        }

        return [
            'orders_count' => \App\Models\Order::count(),
            'revenue' => Payment::where('status', 'paid')->sum('amount'),
            'today_revenue' => Payment::whereDate('created_at', $today)->where('status', 'paid')->sum('amount'),
            'clients_count' => Client::count(),
            'products_count' => \App\Models\StockItem::count(),
            'today_reservations' => Reservation::whereDate('scheduled_at', $today)->count(),
            'active_subscriptions' => \App\Models\Subscription::where('status', 'active')->count(),
            'period' => $today->toFormattedDateString(),
            'revenue_chart' => $chartData,
            'recent_orders' => \App\Models\Order::with('user')->orderBy('created_at', 'desc')->take(5)->get(),
            'recent_reservations' => Reservation::with(['client', 'service'])->whereDate('scheduled_at', '>=', $today)->orderBy('scheduled_at', 'asc')->take(5)->get(),
        ];
    }
}
