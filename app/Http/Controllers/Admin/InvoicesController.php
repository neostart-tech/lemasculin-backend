<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Services\InvoiceService;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Facturation : gérant seulement (routes sous role:admin). */
class InvoicesController extends Controller
{
    public function __construct(private InvoiceService $invoices) {}

    public function index(Request $request): JsonResponse
    {
        $q = Invoice::query();
        if (in_array($request->query('status'), ['unpaid', 'paid', 'cancelled'], true)) {
            $q->where('status', $request->query('status'));
        }
        $search = trim((string) $request->query('search', ''));
        if ($search !== '') {
            $digits = preg_replace('/\D/', '', $search);
            $q->where(function ($w) use ($search, $digits) {
                $w->where('number', 'like', Api::like($search))->orWhere('client_name', 'like', Api::like($search));
                if (strlen($digits) >= 3) {
                    $w->orWhere('client_phone', 'like', Api::like($digits));
                }
            });
        }
        $q->orderByDesc('issued_on')->orderByDesc('id');

        return response()->json(Api::paginate($q, $request, fn ($i) => $this->invoices->serialize($i), [], 10, 100));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->invoices->serialize(Invoice::findOrFail($id)));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->invoices->serialize($this->invoices->create($request->only(['client_id', 'client_name', 'client_phone', 'issued_on', 'lines', 'discount', 'note', 'delivery', 'visit_id', 'order_id']))), 201);
    }

    public function pay(Request $request, int $id): JsonResponse
    {
        $invoice = Invoice::findOrFail($id);

        return response()->json($this->invoices->serialize($this->invoices->pay($invoice, $request->only(['method', 'reference', 'paid_on']))));
    }

    public function cancel(int $id): JsonResponse
    {
        return response()->json($this->invoices->serialize($this->invoices->cancel(Invoice::findOrFail($id))));
    }
}
