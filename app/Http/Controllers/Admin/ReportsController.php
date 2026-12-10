<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class ReportsController extends Controller
{
    public function show(Request $request, ReportService $reports): JsonResponse
    {
        $from = (string) $request->query('from');
        $to = (string) $request->query('to');
        foreach (['from' => $from, 'to' => $to] as $k => $v) {
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                throw ValidationException::withMessages([$k => ['Les dates ne sont pas valides.']]);
            }
        }
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => ['La date de début doit précéder la date de fin.']]);
        }
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1 > ReportService::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => ['La période est trop longue (366 jours au maximum).']]);
        }

        return response()->json($reports->build($from, $to));
    }
}
