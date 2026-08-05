<?php

namespace App\Http\Controllers\Paiements;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\StorePaymentRequest;
use App\Http\Resources\PaiementResource;
use App\Models\Payment;
use App\Models\Order;
use App\Notifications\CommandeTermineeNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use App\Models\User;
use App\Notifications\NouvelleCommandeNotification;
use App\Notifications\StockFaibleNotification;
use App\Notifications\StockEpuiseNotification;
use Illuminate\Http\Request;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use App\Services\CurrentSalon;
use App\Services\PaymentService;
use App\Services\PaymentSettlementService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PaiementController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly PaymentService $paymentService,
        private readonly PaymentSettlementService $settlementService
    ) {
    }

    /**
     * Callback Semoa (appelé par CashPay)
     */
    public function callback(Request $request)
    {
        $token = $request->input('token');

        if (!is_string($token) || trim($token) === '') {
            return response()->json([
                'error' => 'Token manquant',
            ], 400);
        }

        try {
            $payload = JWT::decode(
                $token,
                new Key(
                    config('services.cashpay.apikey'),
                    'HS256'
                )
            );
        } catch (\Throwable) {
            return response()->json([
                'error' => 'JWT invalide',
            ], 400);
        }

        $validated = Validator::make(
            (array) $payload,
            [
                'order_reference' => [
                    'required',
                    'string',
                    'max:255',
                ],
                'amount' => [
                    'required',
                    'numeric',
                    'decimal:0,2',
                    'min:0.01',
                ],
                'state' => [
                    'required',
                    'string',
                    Rule::in(['Paid', 'Failed']),
                ],
            ]
        )->validate();

        $paiement = Payment::with(
            'order.items.stockItem'
        )
            ->where(
                'transaction_id',
                $validated['order_reference']
            )
            ->first();

        if (!$paiement) {
            return response()->json([
                'error' => 'Paiement inconnu',
            ], 404);
        }

        if (
            bccomp(
                $this->money($validated['amount']),
                $this->money($paiement->amount),
                2
            ) !== 0
        ) {
            return response()->json([
                'error' => 'Montant incohérent',
            ], 403);
        }

        /*
         * Les réservations utilisent immédiatement le service
         * transactionnel. Le flux de commande et de stock est
         * conservé provisoirement jusqu'à son durcissement dédié.
         */
        if ($paiement->order_id === null) {
            if ($validated['state'] === 'Paid') {
                $this->settlementService->markPaid(
                    $paiement
                );
            } else {
                $this->settlementService->markFailed(
                    $paiement
                );
            }

            return response()->json([
                'success' => true,
            ]);
        }

        if ($paiement->status === 'paid') {
            return response()->json([
                'success' => true,
            ]);
        }

        DB::transaction(function () use (
            $validated,
            $paiement
        ): void {
            if ($validated['state'] !== 'Paid') {
                $paiement->update([
                    'status' => 'failed',
                    'paid_at' => null,
                ]);

                return;
            }

            $paiement->update([
                'status' => 'paid',
                'paid_at' => now(),
            ]);

            $commande = $paiement->order;

            if (!$commande) {
                return;
            }

            $commande->update(['status' => 'paid']);

            $commande->user->notify(
                new CommandeTermineeNotification(
                    $commande
                )
            );

            foreach ($commande->items as $item) {
                $article = $item->stockItem;

                if (
                    $article->current_stock
                    < $item->quantity
                ) {
                    throw new \Exception(
                        "Stock insuffisant pour l'article "
                        .$article->name
                    );
                }

                $article->decrement(
                    'current_stock',
                    $item->quantity
                );

                $stockRestant = $article->current_stock;

                $admins = User::query()
                    ->where(
                        'salon_id',
                        $paiement->salon_id
                    )
                    ->where('role', 'admin')
                    ->get();

                if ($stockRestant === 0) {
                    Notification::send(
                        $admins,
                        new StockEpuiseNotification(
                            $article
                        )
                    );
                } elseif ($stockRestant <= 3) {
                    Notification::send(
                        $admins,
                        new StockFaibleNotification(
                            $article,
                            $stockRestant
                        )
                    );
                }
            }

            Notification::send(
                User::query()
                    ->where(
                        'salon_id',
                        $paiement->salon_id
                    )
                    ->where('role', 'admin')
                    ->get(),
                new NouvelleCommandeNotification(
                    $commande
                )
            );
        });

        return response()->json([
            'success' => true,
        ]);
    }

    private function money(
        string|int|float|null $amount
    ): string {
        return bcadd(
            (string) ($amount ?? 0),
            '0',
            2
        );
    }

    public function store(StorePaymentRequest $request)
    {
        $salon = $this->currentSalon->forRequest($request);

        $payment = $this->paymentService->processPayment(
            $salon,
            $request->validated()
        );

        return response()->json($payment, 201);
    }

    public function show(Request $request, $id)
    {
        $salon = $this->currentSalon->forRequest($request);
        $paiement = Payment::with('order')
            ->where('salon_id', $salon->id)
            ->findOrFail($id);
        return response()->json(new PaiementResource($paiement));
    }

    public function index(Request $request)
    {
        $salon = $this->currentSalon->forRequest($request);
        $paiements = Payment::with('order')
            ->where('salon_id', $salon->id)
            ->latest()
            ->get();
        return response()->json(PaiementResource::collection($paiements));
    }
}
