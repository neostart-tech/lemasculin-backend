<?php

namespace App\Http\Controllers\commandes;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommandeResource;
use App\Models\Client;
use App\Models\Order;
use App\Notifications\CommandeTraiteeNotification;
use App\Services\CashPayService;
use App\Services\OrderCreationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class CommandeController extends Controller
{
    public function __construct(
        private readonly CashPayService $cashPayService,
        private readonly OrderCreationService $orderCreationService
    ) {
    }

    /**
     * Liste des commandes de l'utilisateur connecté.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'error' => 'Unauthorized',
            ], 401);
        }

        $commandes = Order::with([
            'items.stockItem',
            'payments',
        ])
            ->where('user_id', $user->id)
            ->where('salon_id', $user->salon_id)
            ->latest()
            ->get();

        return CommandeResource::collection($commandes);
    }

    /**
     * Liste de toutes les commandes du salon.
     */
    public function allOrders(Request $request)
    {
        $user = $request->user();

        $commandes = Order::with([
            'items.stockItem',
            'payments',
            'user',
        ])
            ->where('salon_id', $user->salon_id)
            ->latest()
            ->get();

        return CommandeResource::collection($commandes);
    }

    /**
     * Détail d'une commande de l'utilisateur connecté.
     */
    public function show(Request $request, string $id)
    {
        $user = $request->user();

        $commande = Order::with([
            'items.stockItem',
            'payments',
        ])
            ->where('user_id', $user->id)
            ->where('salon_id', $user->salon_id)
            ->findOrFail($id);

        return new CommandeResource($commande);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $salonId = (int) $user->salon_id;

        $validated = $request->validate([
            'phone' => [
                'required',
                'string',
                'max:40',
            ],
            'gateway_id' => [
                'required',
                'integer',
            ],
            'articles' => [
                'required',
                'array',
                'min:1',
            ],
            'articles.*.article_id' => [
                'required',
                'integer',
                Rule::exists('stock_items', 'id')
                    ->where(
                        fn ($query) => $query
                            ->where('salon_id', $salonId)
                    ),
            ],
            'articles.*.quantite' => [
                'required',
                'integer',
                'min:1',
            ],
        ]);

        $client = Client::query()
            ->where('salon_id', $salonId)
            ->where('user_id', $user->id)
            ->first();

        if (!$client) {
            throw ValidationException::withMessages([
                'client' => (
                    'Aucun profil client lié à cet utilisateur.'
                ),
            ]);
        }

        $created = $this->orderCreationService
            ->createPendingOrder(
                $user,
                $client,
                $validated['articles'],
                (int) $validated['gateway_id']
            );

        try {
            $providerResult = $this->cashPayService
                ->createOrder(
                    $created['provider_amount'],
                    $validated['phone'],
                    (int) $validated['gateway_id']
                );
        } catch (Throwable $exception) {
            $this->orderCreationService
                ->markInitializationFailed(
                    $created['order'],
                    $created['payment']
                );

            Log::warning(
                'CashPay order initialization failed.',
                [
                    'exception' => $exception::class,
                ]
            );

            return response()->json([
                'error' => (
                    'Initialisation du paiement impossible.'
                ),
            ], 502);
        }

        if (!$this->isValidProviderResult($providerResult)) {
            $this->orderCreationService
                ->markInitializationFailed(
                    $created['order'],
                    $created['payment']
                );

            return response()->json([
                'error' => (
                    'Réponse du prestataire de paiement invalide.'
                ),
            ], 502);
        }

        try {
            $this->orderCreationService
                ->attachProviderReference(
                    $created['payment'],
                    $providerResult['order_reference']
                );
        } catch (Throwable $exception) {
            $this->orderCreationService
                ->markInitializationFailed(
                    $created['order'],
                    $created['payment']
                );

            Log::warning(
                'CashPay reference persistence failed.',
                [
                    'exception' => $exception::class,
                ]
            );

            return response()->json([
                'error' => (
                    'Initialisation du paiement impossible.'
                ),
            ], 502);
        }

        return response()->json([
            'success' => true,
            'payment_url' => $providerResult['bill_url'],
        ], 201);
    }

    public function traiterCommande(
        Request $request,
        Order $commande
    ) {
        abort_unless(
            (int) $commande->salon_id
                === (int) $request->user()->salon_id,
            404
        );

        $commande->update([
            'status' => 'traite',
        ]);

        $commande->user->notify(
            new CommandeTraiteeNotification($commande)
        );

        return response()->json([
            'message' => 'Commande traitee avec succès',
            'data' => $commande,
        ]);
    }

    private function isValidProviderResult(
        mixed $result
    ): bool {
        return is_array($result)
            && isset(
                $result['order_reference'],
                $result['bill_url']
            )
            && is_string($result['order_reference'])
            && trim($result['order_reference']) !== ''
            && is_string($result['bill_url'])
            && trim($result['bill_url']) !== '';
    }
}
