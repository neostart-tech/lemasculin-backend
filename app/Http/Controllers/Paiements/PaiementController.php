<?php

namespace App\Http\Controllers\Paiements;

use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\StorePaymentRequest;
use App\Http\Resources\PaiementResource;
use App\Models\Payment;
use App\Models\Order;
use App\Notifications\CommandeTermineeNotification;
use App\Services\OrderPaymentSettlementService;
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
        private readonly PaymentSettlementService $settlementService,
        private readonly OrderPaymentSettlementService $orderSettlementService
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

        if ($validated['state'] !== 'Paid') {
            if ($paiement->status !== 'paid') {
                $this->settlementService->markFailed(
                    $paiement
                );
            }

            return response()->json([
                'success' => true,
            ]);
        }

        $result = $this->orderSettlementService
            ->markPaid($paiement);

        if ($result['newly_settled']) {
            $this->sendOrderNotifications(
                $result['order'],
                (int) $paiement->salon_id,
                $result['stock_alerts']
            );
        }

        return response()->json([
            'success' => true,
        ]);
    }

    /**
     * @param array<int, array{
     *     level: string,
     *     item: \App\Models\StockItem
     * }> $stockAlerts
     */
    private function sendOrderNotifications(
        Order $order,
        int $salonId,
        array $stockAlerts
    ): void {
        $order->loadMissing('user');

        if ($order->user) {
            $order->user->notify(
                new CommandeTermineeNotification()
            );
        }

        $admins = User::query()
            ->where('salon_id', $salonId)
            ->where('role', 'admin')
            ->get();

        foreach ($stockAlerts as $alert) {
            if ($alert['level'] === 'empty') {
                Notification::send(
                    $admins,
                    new StockEpuiseNotification(
                        $alert['item']
                    )
                );

                continue;
            }

            Notification::send(
                $admins,
                new StockFaibleNotification(
                    $alert['item']
                )
            );
        }

        Notification::send(
            $admins,
            new NouvelleCommandeNotification()
        );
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
