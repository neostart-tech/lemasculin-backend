<?php

namespace App\Http\Controllers;

use App\Models\DailyAccount;
use App\Models\Payment;
use Illuminate\Http\Request;
use Carbon\Carbon;

class DailyAccountController extends Controller
{
    /**
     * Display a history of daily closure logs.
     */
    public function index()
    {
        return DailyAccount::orderByDesc('date')->paginate(15);
    }

    /**
     * Open or create the daily ledger for today.
     */
    public function store(Request $request)
    {
        $today = Carbon::today()->toDateString();
        $account = DailyAccount::firstOrCreate(
            ['date' => $today],
            ['opening_balance' => $request->opening_balance ?? 0, 'status' => 'open']
        );

        return response()->json($account, 201);
    }

    /**
     * Close the daily register and record actual cash totals.
     */
    public function close(Request $request, DailyAccount $dailyAccount)
    {
        $request->validate(['actual_cash' => 'required|numeric|min:0']);

        $totalIncome = Payment::whereDate('created_at', $dailyAccount->date)
            ->where('status', 'paid')
            ->sum('amount');

        $expectedCash = $dailyAccount->opening_balance + $totalIncome; // Simplified
        $difference = $request->actual_cash - $expectedCash;

        $dailyAccount->update([
            'total_income' => $totalIncome,
            'expected_cash' => $expectedCash,
            'actual_cash' => $request->actual_cash,
            'difference' => $difference,
            'status' => 'closed',
            'closed_by' => $request->user()->id,
            'notes' => $request->notes
        ]);

        return response()->json($dailyAccount);
    }
}
