<?php

namespace App\Http\Controllers;

use App\Models\Report;
use App\Services\CurrentSalon;
use App\Services\ReportService;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function __construct(
        private readonly ReportService $reportService,
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return Report::query()
            ->where('salon_id', $salon->id)
            ->with('generatedBy')
            ->orderByDesc('created_at')
            ->paginate(15);
    }

    public function generate(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $report = $this->reportService->generateRevenueReport(
            $request->start_date,
            $request->end_date,
            $request->user()->id,
            $salon->id
        );

        return response()->json($report, 201);
    }

    public function show(Request $request, Report $report)
    {
        $salon = $this->currentSalon->forRequest($request);
        abort_unless((int) $report->salon_id === (int) $salon->id, 404);

        return $report;
    }
}
