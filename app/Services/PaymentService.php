<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\VoucherStatus;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    /**
     * Register a payment from a customer and apply it to what they owe.
     *
     * With a voucher, the payment goes only to that voucher (a partial or full
     * payment of it). Without one, it pays the customer's outstanding vouchers
     * from the oldest, leaving the last one partially paid if it falls short.
     * The amount cannot exceed what is owed.
     */
    public function collect(
        Customer $customer,
        float $amount,
        PaymentMethod $method,
        ?string $reference,
        User $user,
        ?Voucher $voucher = null,
        ?string $notes = null,
    ): Payment {
        return DB::transaction(function () use ($customer, $amount, $method, $reference, $user, $voucher, $notes) {
            $vouchers = Voucher::query()
                ->visibleTo($user)
                ->where('customer_id', $customer->id)
                ->outstanding()
                ->when($voucher, fn ($q) => $q->whereKey($voucher->id))
                ->orderBy('issued_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $cents = (int) round($amount * 100);
            $owed = $vouchers->sum(fn (Voucher $v) => $this->cents($v->total) - $this->cents($v->paid_amount));

            if ($owed <= 0) {
                throw ValidationException::withMessages(['amount' => $voucher ? 'El comprobante no tiene saldo pendiente.' : 'El cliente no tiene saldo pendiente.']);
            }

            if ($cents <= 0) {
                throw ValidationException::withMessages(['amount' => 'El monto debe ser mayor que cero.']);
            }

            if ($cents > $owed) {
                throw ValidationException::withMessages(['amount' => 'El monto excede el saldo pendiente de '.Number::currency($owed / 100, 'GTQ', 'es_GT').'.']);
            }

            $now = now();
            $payment = Payment::create([
                'folio' => $this->nextFolio(),
                'customer_id' => $customer->id,
                'user_id' => $user->id,
                'amount' => $cents / 100,
                'method' => $method,
                'reference' => $reference,
                'paid_at' => $now,
                'notes' => $notes,
            ]);

            $remaining = $cents;

            foreach ($vouchers as $v) {
                if ($remaining <= 0) {
                    break;
                }

                $balance = $this->cents($v->total) - $this->cents($v->paid_amount);
                $applied = min($remaining, $balance);
                $remaining -= $applied;

                $payment->allocations()->create(['voucher_id' => $v->id, 'amount' => $applied / 100]);

                $settled = $applied === $balance;
                $v->update([
                    'paid_amount' => ($this->cents($v->paid_amount) + $applied) / 100,
                    'status' => $settled ? VoucherStatus::Paid : VoucherStatus::Partial,
                    'paid_at' => $settled ? $now : null,
                ]);
            }

            return $payment->load('allocations');
        });
    }

    private function cents(string|float|int $value): int
    {
        return (int) round((float) $value * 100);
    }

    private function nextFolio(): string
    {
        $last = Payment::lockForUpdate()->latest('id')->value('folio');
        $number = $last ? ((int) substr($last, -6)) + 1 : 1;

        return sprintf('PAG-%06d', $number);
    }
}
