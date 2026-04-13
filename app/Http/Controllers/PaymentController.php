<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Reservation;
use App\Http\Requests\Payment\StorePaymentRequest;
use App\Services\PaymentService;
use Illuminate\Http\Request;

class PaymentController extends Controller
{
    private $paymentService;

    public function __construct(PaymentService $paymentService)
    {
        $this->paymentService = $paymentService;
    }

    /**
     * Display a listing of recent transactions.
     */
    public function index(Request $request)
    {
        return Payment::with('client')->orderByDesc('created_at')->paginate(15);
    }

    /**
     * Create a new payment record.
     */
    public function store(StorePaymentRequest $request)
    {
        $payment = $this->paymentService->processPayment($request->validated());
        return response()->json($payment, 201);
    }

    /**
     * Display transaction details.
     */
    public function show(Payment $payment)
    {
        return $payment->load(['client', 'reservation']);
    }
}
