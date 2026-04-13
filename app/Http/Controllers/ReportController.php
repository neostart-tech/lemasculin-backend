<?php

namespace App\Http\Controllers;

use App\Models\Report;
use App\Services\ReportService;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    private $reportService;

    public function __construct(ReportService $reportService)
    {
        $this->reportService = $reportService;
    }

    /**
     * Display a history of generated reports.
     */
    public function index()
    {
        return Report::with('generatedBy')->orderByDesc('created_at')->paginate(15);
    }

    /**
     * Trigger generation of a new analytics report.
     */
    public function generate(Request $request)
    {
        $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $report = $this->reportService->generateRevenueReport(
            $request->start_date,
            $request->end_date,
            $request->user()->id
        );

        return response()->json($report, 201);
    }

    /**
     * Display a specific report detail.
     */
    public function show(Report $report)
    {
        return $report;
    }
}
