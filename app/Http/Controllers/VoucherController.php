<?php

namespace App\Http\Controllers;

use App\Enums\PaymentMethod;
use App\Enums\VoucherStatus;
use App\Models\Voucher;
use App\Services\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class VoucherController extends Controller
{
    public function index(Request $request): Response
    {
        $search = $request->string('search')->trim()->value();
        $status = $request->enum('status', VoucherStatus::class);

        $vouchers = Voucher::query()
            ->visibleTo($request->user())
            ->with(['customer:id,name', 'receipt:id,folio', 'delivery:id,folio'])
            ->when($search, fn ($q) => $q->where(fn ($q) => $q
                ->whereLike('folio', "%{$search}%")
                ->orWhereHas('customer', fn ($q) => $q->whereLike('name', "%{$search}%"))
                ->orWhereHas('receipt', fn ($q) => $q->whereLike('folio', "%{$search}%"))))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->latest('issued_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('vouchers/Index', [
            'vouchers' => $vouchers,
            'statuses' => VoucherStatus::options(),
            'pendingTotal' => Voucher::balanceOf(Voucher::visibleTo($request->user())),
            'filters' => ['search' => $search, 'status' => $status?->value],
        ]);
    }

    public function show(Request $request, Voucher $voucher): Response
    {
        abort_unless(Voucher::visibleTo($request->user())->whereKey($voucher->id)->exists(), 403);

        $voucher->load([
            'customer:id,name,tax_id,address',
            'receipt:id,folio,duca',
            'delivery:id,folio,type,recipient_name',
            'user:id,name',
            'lines',
            'allocations' => fn ($q) => $q->orderBy('id'),
            'allocations.payment:id,folio,method,reference,paid_at,user_id,amount',
            'allocations.payment.user:id,name',
        ]);

        return Inertia::render('vouchers/Show', [
            'voucher' => $voucher,
            'paymentMethods' => PaymentMethod::options(),
        ]);
    }

    /**
     * Register a full or partial payment of this voucher.
     */
    public function pay(Request $request, Voucher $voucher, PaymentService $payments): RedirectResponse
    {
        abort_unless(Voucher::visibleTo($request->user())->whereKey($voucher->id)->exists(), 403);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'payment_reference' => ['nullable', 'string', 'max:100'],
        ], [], ['amount' => 'monto', 'payment_method' => 'forma de pago', 'payment_reference' => 'referencia']);

        $payment = $payments->collect(
            $voucher->customer,
            (float) $data['amount'],
            PaymentMethod::from($data['payment_method']),
            $data['payment_reference'] ?? null,
            $request->user(),
            $voucher,
        );

        $amount = Number::currency((float) $payment->amount, 'GTQ', 'es_GT');
        $this->toast($voucher->fresh()?->status === VoucherStatus::Paid
            ? "Pago {$payment->folio} de {$amount} registrado; el comprobante {$voucher->folio} quedó pagado."
            : "Abono {$payment->folio} de {$amount} registrado al comprobante {$voucher->folio}.");

        return back();
    }
}
