<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class ClientDashboardController extends Controller
{
    public function reservations(Request $request)
    {
        $user = $request->user();
        
        // Trouver le client relié (si user_id a été migré)
        $client = \App\Models\Client::query()
            ->where('salon_id', $user->salon_id)
            ->where(function ($query) use ($user) {
                $query->where('user_id', $user->id)
                    ->orWhere('phone', $user->name)
                    ->orWhere('email', $user->email);
            })
            ->first();
        
        if (!$client) {
            return response()->json([]);
        }

        $reservations = $client->reservations()->with(['service'])->orderBy('created_at', 'desc')->get();
        
        return response()->json($reservations);
    }
}
