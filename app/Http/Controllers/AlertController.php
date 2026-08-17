<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;

class AlertController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon
    ) {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $query = Alert::query()
            ->where('salon_id', $salon->id);

        if ($request->has('unread')) {
            $query->whereNull('read_at');
        }

        return $query
            ->orderByDesc('created_at')
            ->paginate(20);
    }

    public function markAsRead(
        Request $request,
        Alert $alert
    ) {
        $this->assertSalonAccess($request, $alert);

        $alert->update([
            'read_at' => now(),
        ]);

        return response()->json($alert);
    }

    public function markAllAsRead(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        Alert::query()
            ->where('salon_id', $salon->id)
            ->whereNull('read_at')
            ->update([
                'read_at' => now(),
            ]);

        return response()->json([
            'message' => 'All alerts marked as read.',
        ]);
    }

    public function destroy(
        Request $request,
        Alert $alert
    ) {
        $this->assertSalonAccess($request, $alert);

        $alert->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(
        Request $request,
        Alert $alert
    ): void {
        $salon = $this->currentSalon->forRequest($request);

        abort_unless(
            (int) $alert->salon_id === (int) $salon->id,
            404
        );
    }
}
