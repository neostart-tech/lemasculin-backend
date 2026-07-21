<?php

namespace App\Http\Controllers;

use App\Http\Requests\Client\StoreClientRequest;
use App\Http\Requests\Client\UpdateClientRequest;
use App\Models\Client;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function __construct(private readonly CurrentSalon $currentSalon)
    {
    }

    /**
     * Display a listing of clients.
     */
    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $query = Client::query()
            ->where('salon_id', $salon->id)
            ->with('category');

        if ($request->search) {
            $search = $request->search;
            $query->where(function ($query) use ($search) {
                $query->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        return $query->paginate($request->per_page ?? 15);
    }

    /**
     * Create a new client.
     */
    public function store(StoreClientRequest $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $client = Client::create([
            ...$request->validated(),
            'salon_id' => $salon->id,
        ]);

        return response()->json($client, 201);
    }

    /**
     * Display the specified client.
     */
    public function show(Request $request, Client $client)
    {
        $this->assertSalonAccess($request, $client);

        return $client->load(['category', 'reservations', 'subscriptions', 'referrals']);
    }

    /**
     * Update the specified client.
     */
    public function update(UpdateClientRequest $request, Client $client)
    {
        $this->assertSalonAccess($request, $client);
        $client->update($request->validated());

        return response()->json($client);
    }

    /**
     * Remove the specified client.
     */
    public function destroy(Request $request, Client $client)
    {
        $this->assertSalonAccess($request, $client);
        $client->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(Request $request, Client $client): void
    {
        $salon = $this->currentSalon->forRequest($request);
        abort_unless((int) $client->salon_id === (int) $salon->id, 404);
    }
}
