<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CurrentSalon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    public function __construct(private readonly CurrentSalon $currentSalon)
    {
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $users = User::query()
            ->where('salon_id', $salon->id)
            ->where('id', '!=', $request->user()->id)
            ->get();

        return response()->json($users);
    }

    public function store(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'role' => 'required|string',
        ]);

        $validated['salon_id'] = $salon->id;
        $validated['password'] = Hash::make('password');
        $user = User::create($validated);
        $user->active = true;

        return response()->json($user, 201);
    }

    public function update(Request $request, User $user)
    {
        $this->assertSalonAccess($request, $user);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,' . $user->id,
            'role' => 'required|string',
        ]);

        $user->update($validated);
        $user->active = true;

        return response()->json($user);
    }

    public function destroy(Request $request, User $user)
    {
        $this->assertSalonAccess($request, $user);
        $user->delete();

        return response()->json(null, 204);
    }

    private function assertSalonAccess(Request $request, User $user): void
    {
        $salon = $this->currentSalon->forRequest($request);
        abort_unless((int) $user->salon_id === (int) $salon->id, 404);
    }
}
