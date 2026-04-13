<?php

namespace App\Http\Controllers;

use App\Services\StatService;
use Illuminate\Http\Request;

class StatController extends Controller
{
    private $statService;

    public function __construct(StatService $statService)
    {
        $this->statService = $statService;
    }

    /**
     * Get summary metrics for the admin interface.
     */
    public function dashboard()
    {
        return response()->json($this->statService->getDashboardSummary());
    }
}
