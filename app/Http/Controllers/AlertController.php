<?php

namespace App\Http\Controllers;

use App\Models\Alert;
use Illuminate\Http\Request;

class AlertController extends Controller
{
    /**
     * Display a listing of system alerts.
     */
    public function index(Request $request)
    {
        $query = Alert::query();
        
        if ($request->has('unread')) {
            $query->whereNull('read_at');
        }

        return $query->orderByDesc('created_at')->paginate(20);
    }

    /**
     * Mark an alert as read.
     */
    public function markAsRead(Alert $alert)
    {
        $alert->update(['read_at' => now()]);
        return response()->json($alert);
    }

    /**
     * Mark all alerts as read.
     */
    public function markAllAsRead()
    {
        Alert::whereNull('read_at')->update(['read_at' => now()]);
        return response()->json(['message' => 'All alerts marked as read.']);
    }

    /**
     * Delete an alert.
     */
    public function destroy(Alert $alert)
    {
        $alert->delete();
        return response()->json(null, 204);
    }
}
