<?php

namespace App\Http\Controllers;

use App\Services\CurrentSalon;
use App\Services\StatService;
use Illuminate\Http\Request;

class StatController extends Controller
{
    public function __construct(
        private readonly StatService $statService,
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function dashboard(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return response()->json(
            $this->statService->getDashboardSummary((int) $salon->id)
        );
    }
}
