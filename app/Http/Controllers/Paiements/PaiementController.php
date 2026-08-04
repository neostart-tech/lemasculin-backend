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

class PaiementController extends Controller
{
    public function __construct(
        private readonly CurrentSalon $currentSalon,
        private readonly PaymentService $paymentService
    ) {
    }

    /**
     * Callback Semoa (appelé par CashPay)
     */
    public function callback(Request $request)
    {
        \Log::info("CALLBACK SEMOA RECU", [
            'body' => $request->getContent(),
            'all' => $request->all(),
        ]);

        $token = $request->input('token');
        if (!$token) {
            return response()->json(['error' => 'Token manquant'], 400);
        }

        try {
            $payload = JWT::decode(
                $token,
                new Key(config('services.cashpay.apikey'), 'HS256')
            );
        } catch (\Exception $e) {
            \Log::error("JWT invalide", ['error' => $e->getMessage()]);
            return response()->json(['error' => 'JWT invalide'], 400);
        }

        $paiement = Payment::with('order.items.stockItem')
            ->where('transaction_id', $payload->order_reference)
            ->first();

        if (!$paiement) {
            return response()->json(['error' => 'Paiement inconnu'], 404);
        }

        if ((int) $payload->amount !== (int) $paiement->amount) {
            return response()->json(['error' => 'Montant incohérent'], 403);
        }

        // Sécurité : éviter double callback
        if ($paiement->status === 'paid') {
            return response()->json(['success' => true]);
        }

        DB::transaction(function () use ($payload, $paiement) {

            if ($payload->state !== 'Paid') {
                $paiement->update(['status' => 'failed']);
                return;
            }

            // Paiement OK
            $paiement->update([
                'status' => 'paid',
                'paid_at' => now(),
            ]);
            $commande = $paiement->order;
            if ($commande) {
                $commande->update(['status' => 'paid']);

                // Envoyer notification à l’utilisateur
                $commande->user->notify(new CommandeTermineeNotification($commande));

                // Décrémentation stock des articles
                foreach ($commande->items as $item) {

                    $article = $item->stockItem;

                    if ($article->current_stock < $item->quantity) {
                        throw new \Exception(
                            "Stock insuffisant pour l'article {$article->name}"
                        );
                    }

                    $article->decrement('current_stock', $item->quantity);

                    // Notifications stock
                    $stockRestant = $article->current_stock;
                    $admins = User::query()
                        ->where('salon_id', $paiement->salon_id)
                        ->where('role', 'admin')
                        ->get();

                    if ($stockRestant === 0) {
                        Notification::send(
                            $admins,
                            new StockEpuiseNotification($article)
                        );
                    } elseif ($stockRestant <= 3) {
                        Notification::send(
                            $admins,
                            new StockFaibleNotification($article, $stockRestant)
                        );
                    }
                }

                // Notification commande terminée aux admins
                Notification::send(
                    User::query()
                        ->where('salon_id', $paiement->salon_id)
                        ->where('role', 'admin')
                        ->get(),
                    new NouvelleCommandeNotification($commande)
                );
            }
        });

        return response()->json(['success' => true]);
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
