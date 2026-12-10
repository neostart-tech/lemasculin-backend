<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** AdminReport : mêmes définitions que utils/reports.ts (buildReport). Montants en entiers. */
class ReportService
{
    public const MAX_DAYS = 366;

    public function build(string $from, string $to): array
    {
        $visits = DB::table('visits')->whereBetween('visited_on', [$from, $to])
            ->get(['client_id', 'service_id', 'service_name', 'staff_id', 'staff_name', 'amount', 'visited_on', 'subscription_id']);
        $sales = DB::table('subscriptions')->whereBetween('sold_on', [$from, $to])->get(['package_id', 'package_name', 'sold_on', 'amount']);
        $orders = DB::table('orders')->whereIn('status', ['paid', 'ready', 'completed'])->whereNotNull('paid_at')
            ->whereBetween('paid_at', ["$from 00:00:00", "$to 23:59:59"])->get(['id', 'total', 'paid_at']);
        $lines = $orders->isEmpty() ? collect() : DB::table('order_lines')->whereIn('order_id', $orders->pluck('id'))->get(['order_id', 'product_id', 'name', 'quantity', 'unit_price']);

        $days = [];
        $day = function (string $d) use (&$days) {
            return $days[$d] ??= ['date' => $d, 'visits_count' => 0, 'visits_amount' => 0, 'subscriptions_count' => 0, 'subscriptions_amount' => 0, 'orders_count' => 0, 'orders_amount' => 0];
        };
        foreach ($visits as $v) {
            $d = substr($v->visited_on, 0, 10);
            $row = $day($d);
            $row['visits_count']++;
            $row['visits_amount'] += (int) $v->amount;
            $days[$d] = $row;
        }
        foreach ($sales as $s) {
            $d = substr($s->sold_on, 0, 10);
            $row = $day($d);
            $row['subscriptions_count']++;
            $row['subscriptions_amount'] += (int) $s->amount;
            $days[$d] = $row;
        }
        foreach ($orders as $o) {
            $d = substr($o->paid_at, 0, 10);
            $row = $day($d);
            $row['orders_count']++;
            $row['orders_amount'] += (int) $o->total;
            $days[$d] = $row;
        }
        ksort($days);

        $byCount = fn (string $key) => fn ($a, $b) => $b[$key] <=> $a[$key] ?: $b['amount'] <=> $a['amount'] ?: strcmp($a['name'], $b['name']);

        $groupServices = function ($rows) use ($byCount) {
            $g = [];
            foreach ($rows as $v) {
                $k = $v->service_id !== null ? "id:{$v->service_id}" : "name:{$v->service_name}";
                $g[$k] ??= ['service_id' => $v->service_id ? (int) $v->service_id : null, 'name' => trim($v->service_name) ?: 'Autre soin', 'visits_count' => 0, 'amount' => 0];
                $g[$k]['visits_count']++;
                $g[$k]['amount'] += (int) $v->amount;
            }
            $g = array_values($g);
            usort($g, $byCount('visits_count'));

            return $g;
        };

        $staffGroups = [];
        foreach ($visits as $v) {
            $staffGroups[$v->staff_id !== null ? "id:{$v->staff_id}" : "name:{$v->staff_name}"][] = $v;
        }
        $staff = [];
        foreach ($staffGroups as $rows) {
            $rows = collect($rows);
            $first = $rows->first();
            $staff[] = [
                'staff_id' => $first->staff_id ? (int) $first->staff_id : null,
                'name' => trim($first->staff_name) ?: 'Sans employé',
                'visits_count' => $rows->count(),
                'amount' => (int) $rows->sum('amount'),
                'clients_count' => $rows->pluck('client_id')->unique()->count(),
                'days_count' => $rows->pluck('visited_on')->map(fn ($d) => substr($d, 0, 10))->unique()->count(),
                'services' => $groupServices($rows),
            ];
        }
        usort($staff, $byCount('amount'));

        $packages = [];
        foreach ($sales as $s) {
            $k = $s->package_id !== null ? "id:{$s->package_id}" : "name:{$s->package_name}";
            $packages[$k] ??= ['package_id' => $s->package_id ? (int) $s->package_id : null, 'name' => trim($s->package_name) ?: 'Forfait', 'sold_count' => 0, 'amount' => 0];
            $packages[$k]['sold_count']++;
            $packages[$k]['amount'] += (int) $s->amount;
        }
        $packages = array_values($packages);
        usort($packages, $byCount('sold_count'));

        $products = [];
        foreach ($lines as $l) {
            $k = $l->product_id !== null ? "id:{$l->product_id}" : "name:{$l->name}";
            $products[$k] ??= ['product_id' => $l->product_id ? (int) $l->product_id : null, 'name' => trim($l->name) ?: 'Produit', 'quantity' => 0, 'amount' => 0];
            $products[$k]['quantity'] += (int) $l->quantity;
            $products[$k]['amount'] += (int) $l->quantity * (int) $l->unit_price;
        }
        $products = array_values($products);
        usort($products, $byCount('quantity'));

        return [
            'from' => $from, 'to' => $to,
            'visits_count' => $visits->count(),
            'visits_amount' => (int) $visits->sum('amount'),
            'subscription_sessions_count' => $visits->whereNotNull('subscription_id')->map(fn ($v) => $v->subscription_id.'|'.substr($v->visited_on, 0, 10))->unique()->count(),
            'clients_count' => $visits->pluck('client_id')->unique()->count(),
            'subscriptions_sold_count' => $sales->count(),
            'subscriptions_sold_amount' => (int) $sales->sum('amount'),
            'orders_count' => $orders->count(),
            'orders_amount' => (int) $orders->sum('total'),
            'days' => array_values($days),
            'services' => $groupServices($visits),
            'staff' => $staff,
            'packages' => $packages,
            'products' => $products,
        ];
    }
}
