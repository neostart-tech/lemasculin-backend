<?php

namespace App\Http\Controllers;

use App\Models\Salon;
use App\Services\CurrentSalon;
use App\Services\ReservationDepositService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReservationDepositSettingsController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly ReservationDepositService $deposits
    ) {
    }

    public function publicShow(Request $request)
    {
        $salon = $request->attributes->get('salon');

        abort_unless($salon instanceof Salon, 404);

        return response()->json(
            $this->deposits->configuration($salon)
        );
    }

    public function show(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        return response()->json(
            $this->deposits->configuration($salon)
        );
    }

    public function update(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $validated = $request->validate([
            'deposit_enabled' => [
                'required',
                'boolean',
            ],
            'deposit_amount' => [
                'required',
                'numeric',
                'min:0',
                Rule::when(
                    $request->boolean('deposit_enabled'),
                    ['gt:0']
                ),
            ],
        ]);

        $configuration = $this->deposits->update(
            $salon,
            (bool) $validated['deposit_enabled'],
            (float) $validated['deposit_amount']
        );

        return response()->json($configuration);
    }
}
