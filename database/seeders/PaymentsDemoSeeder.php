<?php

namespace Database\Seeders;

use App\Enums\PaymentMethod;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\User;
use App\Models\Voucher;
use App\Services\PaymentService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Demo payments: a customer payment spread over several vouchers and partial
 * payments of single vouchers, so the account statement shows every case.
 * Additive: it skips itself if it already ran.
 */
class PaymentsDemoSeeder extends Seeder
{
    private const string MARKER = 'Pago demo';

    public function run(PaymentService $payments): void
    {
        if (Payment::where('notes', 'like', self::MARKER.'%')->exists()) {
            $this->command->info('PaymentsDemoSeeder ya se ejecutó; no se agregan pagos.');

            return;
        }

        $user = User::role('Administrador')->first() ?? User::firstOrFail();
        $customers = Customer::orderBy('id')->take(2)->get();

        if ($customers->count() < 2) {
            return;
        }

        [$first, $second] = [$customers[0], $customers[1]];
        $owed = fn (Customer $c) => Voucher::balanceOf(Voucher::where('customer_id', $c->id));

        $today = Carbon::now();

        try {
            // Yesterday: the first customer pays about half of what it owes;
            // it covers the oldest vouchers and leaves one partially paid.
            if ($owed($first) > 0) {
                Carbon::setTestNow($today->copy()->subDay()->setTime(10, 30));
                $payments->collect($first, round($owed($first) * 0.45, 2), PaymentMethod::Transfer, 'BI-20261118-0457', $user,
                    notes: self::MARKER.': transferencia aplicada a los comprobantes más antiguos.');
            }

            // Today: the second customer makes a partial payment of its latest voucher...
            $latest = Voucher::where('customer_id', $second->id)->outstanding()->latest('issued_at')->latest('id')->first();

            if ($latest !== null) {
                Carbon::setTestNow($today->copy()->setTime(9, 15));
                $payments->collect($second, round($latest->balance * 0.4, 2), PaymentMethod::Cash, null, $user, $latest,
                    self::MARKER.': abono parcial en mostrador.');
            }

            // ...and later pays Q300 by check, applied to its oldest vouchers.
            if ($owed($second) > 0) {
                Carbon::setTestNow($today->copy()->setTime(11, 45));
                $payments->collect($second, min(300, $owed($second)), PaymentMethod::Check, 'CH-000812', $user,
                    notes: self::MARKER.': cheque aplicado automáticamente.');
            }
        } finally {
            Carbon::setTestNow();
        }

        $this->command->info('PaymentsDemoSeeder: pagos y abonos de prueba registrados.');
    }
}
