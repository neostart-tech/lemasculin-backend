<?php

namespace App\Http\Controllers\commandes;

use App\Http\Controllers\Controller;
use App\Http\Resources\CommandeResource;
use App\Notifications\CommandeTraiteeNotification;
use App\Services\CashPayService;
use Illuminate\Http\Request;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockItem;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;


class CommandeController extends Controller
{
    /**
     * Liste des commandes de l'utilisateur connecté
     */
    public function index()
    {
        $user = auth()->user();
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $commandes = Order::with([
            'items.stockItem',
            'payments'
        ])
            ->where('user_id', $user->id)
            ->latest()
            ->get();

        return CommandeResource::collection($commandes);
    }

    /**
     * Liste de toutes les commandes (admin)
     */
    public function allOrders()
    {
        $commandes = Order::with([
            'items.stockItem',
            'payments',
            'user'
        ])
            ->where('salon_id', auth()->user()->salon_id)
            ->latest()
            ->get();
        return CommandeResource::collection($commandes);
    }

    /**
     * Détail d'une commande
     */
    public function show(string $id)
    {
        $commande = Order::with([
            'items.stockItem',
            'payments'
        ])
            ->where('user_id', auth()->id())
            ->where('salon_id', auth()->user()->salon_id)
            ->findOrFail($id);

        return new CommandeResource($commande);
    }


    public function store(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'gateway_id' => 'required|integer',
            'articles' => 'required|array|min:1',
            'articles.*.article_id' => 'required|integer|exists:stock_items,id',
            'articles.*.quantite' => 'required|integer|min:1',
        ]);

        $paymentUrl = null;

        DB::transaction(function () use ($request, &$paymentUrl) {

            // Calcul total
            $total = 0;
            $lignes = [];

            foreach ($request->articles as $item) {
                $article = StockItem::query()
                    ->where('salon_id', auth()->user()->salon_id)
                    ->lockForUpdate()
                    ->findOrFail($item['article_id']);

                if ($article->current_stock < $item['quantite']) {
                    throw new \Exception("Stock insuffisant pour " . $article->name);
                }

                $prix = $article->unit_price;
                $total += $prix * $item['quantite'];

                $lignes[] = [
                    'article' => $article,
                    'quantite' => $item['quantite'],
                    'prix' => $prix,
                ];
            }

            // Création commande
            $commande = Order::create([
                'salon_id' => auth()->user()->salon_id,
                'id' => \Illuminate\Support\Str::uuid(),
                'reference' => 'CMD-' . time(),
                'total_price' => $total,
                'status' => 'pending',
                'user_id' => auth()->id(),
            ]);

            // Détails de commande
            foreach ($lignes as $ligne) {

                OrderItem::create([
                    'id' => \Illuminate\Support\Str::uuid(),
                    'order_id' => $commande->id,
                    'stock_item_id' => $ligne['article']->id,
                    'quantity' => $ligne['quantite'],
                    'unit_price' => $ligne['prix'],
                ]);
            }


            // Paiement (PENDING)
            $paiement = Payment::create([
                'salon_id' => auth()->user()->salon_id,
                'order_id' => $commande->id,
                'moyen_paiement' => $request->gateway_id,
                'transaction_id' => 'TMP-' . uniqid(),
                'amount' => $total,
                'status' => 'pending',
                'client_id' => auth()->id(), // temporaire, à ajuster si besoin
                'payment_method' => 'Semoa',
            ]);

            // Appel Semoa POS
            try {
                $cashpay = app(CashPayService::class);

                $result = $cashpay->createOrder(
                    (int) $total,
                    $request->phone,
                    (int) $request->gateway_id
                );
            } catch (\Throwable $e) {
                logger()->error('Erreur Semoa', [
                    'message' => $e->getMessage()
                ]);

                throw new \Exception("Erreur lors de l'initialisation du paiement : " . $e->getMessage());
            }

            // Mise à jour ref Semoa
            $paiement->update([
                'transaction_id' => $result['order_reference']
            ]);

            $paymentUrl = $result['bill_url'];
        });

        return response()->json([
            'success' => true,
            'payment_url' => $paymentUrl,
        ], 201);
    }

    public function traiterCommande(Order $commande)
    {
        abort_unless((int) $commande->salon_id === (int) auth()->user()->salon_id, 404);

        $commande->update([
            'status' => 'traite'
        ]);

        // Envoyer notification à l'utilisateur
        $commande->user->notify(new CommandeTraiteeNotification($commande));

        return response()->json([
            'message' => 'Commande traitee avec succès',
            'data' => $commande
        ]);
    }
}
