<?php

namespace App\Http\Controllers;

use App\Enums\PaymentMethod;
use App\Models\Customer;
use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PaymentController extends Controller
{
    /**
     * Register a payment from the customer; it is applied automatically to the
     * oldest outstanding vouchers.
     */
    public function store(Request $request, Customer $customer, PaymentService $payments): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [], ['amount' => 'monto', 'payment_method' => 'forma de pago', 'payment_reference' => 'referencia', 'notes' => 'observaciones']);

        $payment = $payments->collect(
            $customer,
            (float) $data['amount'],
            PaymentMethod::from($data['payment_method']),
            $data['payment_reference'] ?? null,
            $request->user(),
            notes: $data['notes'] ?? null,
        );

        $count = $payment->allocations->count();
        $amount = Number::currency((float) $payment->amount, 'GTQ', 'es_GT');
        $this->toast("Pago {$payment->folio} de {$amount} aplicado a {$count} comprobante(s).");

        return to_route('payments.show', $payment);
    }

    /**
     * Payment receipt: what was received and which vouchers it paid.
     */
    public function show(Request $request, Payment $payment): Response
    {
        abort_unless(Payment::visibleTo($request->user())->whereKey($payment->id)->exists(), 403);

        $payment->load([
            'customer:id,name,tax_id,address',
            'user:id,name',
            'allocations' => fn ($q) => $q->orderBy('id'),
            'allocations.voucher:id,folio,receipt_id,total,paid_amount,status,issued_at',
            'allocations.voucher.receipt:id,folio',
        ]);

        return Inertia::render('payments/Show', [
            'payment' => $payment,
            'methodLabel' => $payment->method->label(),
        ]);
    }
}
