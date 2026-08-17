<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\StockItem;
use App\Models\Subscription;
use Carbon\Carbon;

class StatService
{
    public function getDashboardSummary(int $salonId): array
    {
        $today = Carbon::today();
        $chartData = [];

        for ($i = 6; $i >= 0; $i--) {
            $date = Carbon::today()->subDays($i);

            $revenue = Payment::query()
                ->where('salon_id', $salonId)
                ->whereDate('created_at', $date)
                ->where('status', 'paid')
                ->sum('amount');

            $chartData[] = [
                'label' => $date->locale('fr')->isoFormat('ddd'),
                'value' => (float) $revenue,
            ];
        }

        return [
            'orders_count' => Order::query()
                ->where('salon_id', $salonId)
                ->count(),
            'revenue' => Payment::query()
                ->where('salon_id', $salonId)
                ->where('status', 'paid')
                ->sum('amount'),
            'today_revenue' => Payment::query()
                ->where('salon_id', $salonId)
                ->whereDate('created_at', $today)
                ->where('status', 'paid')
                ->sum('amount'),
            'clients_count' => Client::query()
                ->where('salon_id', $salonId)
                ->count(),
            'products_count' => StockItem::query()
                ->where('salon_id', $salonId)
                ->count(),
            'today_reservations' => Reservation::query()
                ->where('salon_id', $salonId)
                ->whereDate('scheduled_at', $today)
                ->count(),
            'active_subscriptions' => Subscription::query()
                ->where('salon_id', $salonId)
                ->where('status', 'active')
                ->count(),
            'period' => $today->toFormattedDateString(),
            'revenue_chart' => $chartData,
            'recent_orders' => Order::query()
                ->where('salon_id', $salonId)
                ->with('user')
                ->orderByDesc('created_at')
                ->take(5)
                ->get(),
            'recent_reservations' => Reservation::query()
                ->where('salon_id', $salonId)
                ->with(['client', 'service'])
                ->whereDate('scheduled_at', '>=', $today)
                ->orderBy('scheduled_at')
                ->take(5)
                ->get(),
        ];
    }
}
