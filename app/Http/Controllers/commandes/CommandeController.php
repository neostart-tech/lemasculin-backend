<?php

namespace App\Http\Controllers\commandes;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommandeResource;
use App\Models\Client;
use App\Models\Order;
use App\Notifications\CommandeTraiteeNotification;
use App\Payments\InvalidPaymentProviderResponseException;
use App\Payments\PaymentInitializationRequest;
use App\Payments\PaymentMethod;
use App\Payments\PaymentProvider;
use App\Services\OrderCreationService;
use App\Services\Payments\PaymentProviderResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class CommandeController extends Controller
{
    public function __construct(
        private readonly PaymentProviderResolver $paymentProviderResolver,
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
                Rule::exists('gateways', 'semoa_id')
                    ->where(
                        fn ($query) => $query
                            ->where('actif', true)
                    ),
            ],
            'payment_method' => [
                'required',
                'string',
                Rule::in([
                    PaymentMethod::TMONEY->value,
                    PaymentMethod::FLOOZ->value,
                ]),
            ],
            'payment_provider' => [
                'required',
                'string',
                Rule::in([
                    PaymentProvider::CASHPAY->value,
                ]),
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

        $paymentMethod = PaymentMethod::from(
            $validated['payment_method']
        );

        $paymentProvider = PaymentProvider::from(
            $validated['payment_provider']
        );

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
                $paymentMethod,
                $paymentProvider,
                (int) $validated['gateway_id']
            );

        try {
            $provider = $this->paymentProviderResolver
                ->resolve($paymentProvider);

            $providerResult = $provider
                ->initialize(
                    new PaymentInitializationRequest(
                        method: $paymentMethod,
                        amount: $created['provider_amount'],
                        phone: $validated['phone'],
                        providerOptionId: (
                            (int) $validated['gateway_id']
                        )
                    )
                );
        } catch (
            InvalidPaymentProviderResponseException $exception
        ) {
            $this->orderCreationService
                ->markInitializationFailed(
                    $created['order'],
                    $created['payment']
                );

            Log::warning(
                'Payment provider returned an invalid response.',
                [
                    'exception' => $exception::class,
                ]
            );

            return response()->json([
                'error' => (
                    'Réponse du prestataire de paiement invalide.'
                ),
            ], 502);
        } catch (Throwable $exception) {
            $this->orderCreationService
                ->markInitializationFailed(
                    $created['order'],
                    $created['payment']
                );

            Log::warning(
                'Payment provider initialization failed.',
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

        try {
            $this->orderCreationService
                ->attachProviderReference(
                    $created['payment'],
                    $providerResult->reference
                );
        } catch (Throwable $exception) {
            $this->orderCreationService
                ->markInitializationFailed(
                    $created['order'],
                    $created['payment']
                );

            Log::warning(
                'Payment provider reference persistence failed.',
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
            'payment_url' => $providerResult->paymentUrl,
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

}
