<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Payment;
use App\Models\Rate;
use App\Models\Receipt;
use App\Models\User;
use App\Models\Voucher;
use App\Models\Warehouse;
use App\Services\DeliveryService;
use App\Services\ReceptionService;
use App\Support\Permissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Customer $customer;

    private Receipt $receipt;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole(Permissions::SUPER_ADMIN);
        $this->customer = Customer::factory()->create();

        // Each box: handling Q100 → one voucher of Q100 per delivery.
        Rate::create(['service' => 'manejo', 'amount' => 100]);

        $this->receipt = app(ReceptionService::class)->register([
            'customer_id' => $this->customer->id,
            'warehouse_id' => Warehouse::factory()->create()->id,
            'received_at' => '2026-10-01 08:00:00',
            'units' => array_fill(0, 3, ['type' => 'caja']),
        ], $this->admin);
    }

    /**
     * Deliver the n-th box (one voucher of Q100 each), issued one day apart.
     */
    private function voucher(int $n): Voucher
    {
        Carbon::setTestNow(Carbon::parse('2026-10-10 12:00:00')->addDays($n));
        $unit = $this->receipt->units()->orderBy('id')->skip($n)->firstOrFail();

        $delivery = app(DeliveryService::class)->register($this->receipt, [
            'unit_ids' => [$unit->id], 'type' => 'retiro', 'recipient_name' => 'X',
        ], $this->admin);

        return $delivery->voucher;
    }

    public function test_voucher_accepts_partial_payments_until_settled(): void
    {
        $voucher = $this->voucher(0);
        $this->assertSame('100.00', $voucher->total);

        $this->actingAs($this->admin)->post(route('vouchers.pay', $voucher), [
            'amount' => 30, 'payment_method' => 'efectivo',
        ])->assertSessionHasNoErrors();

        $voucher->refresh();
        $this->assertSame('abonado', $voucher->status->value);
        $this->assertSame('30.00', $voucher->paid_amount);
        $this->assertSame(70.0, $voucher->balance);
        $this->assertNull($voucher->paid_at);

        // More than the balance is rejected.
        $this->actingAs($this->admin)->post(route('vouchers.pay', $voucher), [
            'amount' => 70.01, 'payment_method' => 'efectivo',
        ])->assertSessionHasErrors('amount');

        $this->actingAs($this->admin)->post(route('vouchers.pay', $voucher), [
            'amount' => 70, 'payment_method' => 'transferencia', 'payment_reference' => 'BI-1',
        ])->assertSessionHasNoErrors();

        $voucher->refresh();
        $this->assertSame('pagado', $voucher->status->value);
        $this->assertSame(0.0, $voucher->balance);
        $this->assertNotNull($voucher->paid_at);
        $this->assertSame(['PAG-000001', 'PAG-000002'], Payment::orderBy('id')->pluck('folio')->all());
    }

    public function test_customer_payment_is_applied_to_oldest_vouchers_first(): void
    {
        $first = $this->voucher(0);
        $second = $this->voucher(1);
        $third = $this->voucher(2);

        // The first one already has a Q40 partial payment.
        $this->actingAs($this->admin)->post(route('vouchers.pay', $first), ['amount' => 40, 'payment_method' => 'efectivo']);

        $this->actingAs($this->admin)->post(route('payments.store', $this->customer), [
            'amount' => 120, 'payment_method' => 'cheque', 'payment_reference' => 'CH-55',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $payment = Payment::latest('id')->firstOrFail();
        $this->assertSame('120.00', $payment->amount);
        $this->assertSame(
            [[$first->id, '60.00'], [$second->id, '60.00']],
            $payment->allocations()->orderBy('id')->get()->map(fn ($a) => [$a->voucher_id, $a->amount])->all(),
        );

        $this->assertSame('pagado', $first->fresh()->status->value);
        $this->assertSame('abonado', $second->fresh()->status->value);
        $this->assertSame(40.0, $second->fresh()->balance);
        $this->assertSame('pendiente', $third->fresh()->status->value);

        // Customer now owes 40 + 100.
        $this->assertSame(140.0, Voucher::balanceOf(Voucher::where('customer_id', $this->customer->id)));

        $this->actingAs($this->admin)->post(route('payments.store', $this->customer), [
            'amount' => 140.01, 'payment_method' => 'efectivo',
        ])->assertSessionHasErrors('amount');
    }

    public function test_voided_vouchers_are_skipped_and_partially_paid_deliveries_cannot_be_cancelled(): void
    {
        $unit = $this->receipt->units()->orderBy('id')->firstOrFail();
        $home = app(DeliveryService::class)->register($this->receipt, [
            'unit_ids' => [$unit->id], 'type' => 'domicilio', 'recipient_name' => 'X', 'destination_address' => 'Zona 1',
        ], $this->admin);
        $other = $this->voucher(1);

        app(DeliveryService::class)->cancel($home);
        $this->assertSame('anulado', $home->voucher->fresh()->status->value);

        $this->actingAs($this->admin)->post(route('payments.store', $this->customer), ['amount' => 100, 'payment_method' => 'efectivo'])
            ->assertSessionHasNoErrors();
        $this->assertSame('pagado', $other->fresh()->status->value);

        // A partial payment blocks the cancellation of a home delivery.
        $unit = $this->receipt->units()->where('status', 'almacenado')->orderBy('id')->firstOrFail();
        $home = app(DeliveryService::class)->register($this->receipt, [
            'unit_ids' => [$unit->id], 'type' => 'domicilio', 'recipient_name' => 'X', 'destination_address' => 'Zona 1',
        ], $this->admin);
        $this->actingAs($this->admin)->post(route('vouchers.pay', $home->voucher), ['amount' => 10, 'payment_method' => 'efectivo']);

        $this->actingAs($this->admin)->post(route('deliveries.cancel', $home))->assertSessionHasErrors('status');
        $this->assertSame('programada', Delivery::find($home->id)->status->value);
    }

    public function test_pages_show_balances_and_permissions_apply(): void
    {
        $voucher = $this->voucher(0);
        $this->actingAs($this->admin)->post(route('vouchers.pay', $voucher), ['amount' => 25, 'payment_method' => 'efectivo']);
        $payment = Payment::firstOrFail();

        $this->actingAs($this->admin)->get(route('customers.show', $this->customer))
            ->assertInertia(fn (Assert $page) => $page
                ->has('outstanding', 1)
                ->where('outstanding.0.balance', 75)
                ->has('payments', 1)
                ->where('receipts.0.paid', 25)
                ->where('receipts.0.pending', 75));

        $this->actingAs($this->admin)->get(route('vouchers.index'))
            ->assertInertia(fn (Assert $page) => $page->where('pendingTotal', 75));

        $this->actingAs($this->admin)->get(route('payments.show', $payment))->assertOk();
        $this->actingAs($this->admin)->get(route('vouchers.show', $voucher))
            ->assertInertia(fn (Assert $page) => $page->has('voucher.allocations', 1));

        $auditor = User::factory()->create()->assignRole('Auditor');
        $this->actingAs($auditor)->get(route('payments.show', $payment))->assertOk();
        $this->actingAs($auditor)->post(route('payments.store', $this->customer), ['amount' => 10, 'payment_method' => 'efectivo'])
            ->assertForbidden();

        // A user without access to the voucher's warehouse cannot see its payment.
        $outsider = User::factory()->create()->assignRole('Cajero');
        $this->actingAs($outsider)->get(route('payments.show', $payment))->assertForbidden();
    }
}
