<?php

namespace App\Http\Controllers;

use App\Models\DailyAccount;
use App\Models\Payment;
use App\Services\CurrentSalon;
use Carbon\Carbon;
use Illuminate\Http\Request;

class DailyAccountController extends Controller
{
    public function __construct(private readonly CurrentSalon $currentSalon)
    {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return DailyAccount::query()
            ->where('salon_id', $salon->id)
            ->orderByDesc('date')
            ->paginate(15);
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $today = Carbon::today()->toDateString();

        $account = DailyAccount::firstOrCreate(
            ['salon_id' => $salon->id, 'date' => $today],
            ['opening_balance' => $request->opening_balance ?? 0, 'status' => 'open']
        );

        return response()->json($account, 201);
    }

    public function close(Request $request, DailyAccount $dailyAccount)
    {
        $salon = $this->currentSalon->forRequest($request);
        abort_unless((int) $dailyAccount->salon_id === (int) $salon->id, 404);

        $request->validate(['actual_cash' => 'required|numeric|min:0']);

        $totalIncome = Payment::query()
            ->where('salon_id', $salon->id)
            ->whereDate('created_at', $dailyAccount->date)
            ->where('status', 'paid')
            ->sum('amount');

        $expectedCash = $dailyAccount->opening_balance + $totalIncome;
        $difference = $request->actual_cash - $expectedCash;

        $dailyAccount->update([
            'total_income' => $totalIncome,
            'expected_cash' => $expectedCash,
            'actual_cash' => $request->actual_cash,
            'difference' => $difference,
            'status' => 'closed',
            'closed_by' => $request->user()->id,
            'notes' => $request->notes,
        ]);

        return response()->json($dailyAccount);
    }
}
