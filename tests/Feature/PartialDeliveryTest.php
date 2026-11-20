<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Rate;
use App\Models\Receipt;
use App\Models\StorageUnit;
use App\Models\User;
use App\Models\Voucher;
use App\Models\Warehouse;
use App\Services\BillingService;
use App\Services\ReceptionService;
use App\Support\Permissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class PartialDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Receipt $receipt;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole(Permissions::SUPER_ADMIN);

        Rate::create(['service' => 'almacenaje', 'unit_type' => 'palet', 'amount' => 5, 'free_days' => 5]);
        Rate::create(['service' => 'manejo', 'amount' => 10]);
        Rate::create(['service' => 'domicilio', 'amount' => 150]);

        // Received Oct 1 → 10 days on Oct 10 (5 billable × Q5 = Q25 for the whole pallet).
        $this->receipt = app(ReceptionService::class)->register([
            'customer_id' => Customer::factory()->create()->id,
            'warehouse_id' => Warehouse::factory()->create()->id,
            'received_at' => '2026-10-01 08:00:00',
            'units' => [
                ['type' => 'contenedor'],
                ['type' => 'palet', 'parent_index' => 0, 'pieces' => 480],
                ['type' => 'palet', 'pieces' => 3],
                ['type' => 'palet'],
            ],
        ], $this->admin);
    }

    private function unit(string $code): StorageUnit
    {
        return $this->receipt->units()->where('code', 'like', "%{$code}")->firstOrFail();
    }

    /**
     * @param  array<int, int>  $pieces
     * @param  array<string, mixed>  $data
     */
    private function deliver(array $unitIds, array $pieces = [], array $data = [])
    {
        return $this->actingAs($this->admin)->post(route('deliveries.store', $this->receipt), $data + [
            'unit_ids' => $unitIds,
            'pieces' => $pieces,
            'type' => 'retiro',
            'recipient_name' => 'Juan Pérez',
        ]);
    }

    public function test_part_of_a_line_leaves_and_is_charged_proportionally(): void
    {
        $pallet = $this->unit('PAL01');

        $this->deliver([$pallet->id], [$pallet->id => 120])->assertSessionHasNoErrors();

        $pallet->refresh();
        $this->assertSame('almacenado', $pallet->status->value);
        $this->assertSame(120, $pallet->delivered_pieces);
        $this->assertSame(360, $pallet->remaining_pieces);
        $this->assertSame('parcial', $this->receipt->fresh()->status->value);

        // 120/480 of Q25 storage and of Q10 handling.
        $voucher = Voucher::firstOrFail();
        $this->assertSame('8.75', $voucher->total);
        $storage = $voucher->lines()->where('concept', 'almacenaje')->firstOrFail();
        $this->assertSame('120.00', $storage->quantity);
        $this->assertSame('0.0521', $storage->unit_price);
        $this->assertSame('6.25', $storage->amount);
        $this->assertStringContainsString('120 de 480 pza', $storage->description);
        $this->assertSame(120, Delivery::firstOrFail()->units()->firstOrFail()->pivot->pieces);

        // Oct 12: the remaining 360 leave (12 days, 7 billable × Q5 = Q35 × 360/480) and the handling left.
        Carbon::setTestNow('2026-10-12 09:00:00');
        $this->deliver([$pallet->id])->assertSessionHasNoErrors();

        $last = Voucher::latest('id')->firstOrFail();
        $this->assertSame('26.25', $last->lines()->where('concept', 'almacenaje')->value('amount'));
        $this->assertSame('7.50', $last->lines()->where('concept', 'manejo')->value('amount'));
        $this->assertSame('entregado', $pallet->fresh()->status->value);
        $this->assertSame(480, $pallet->fresh()->delivered_pieces);
        // The container closes once its only pallet is empty.
        $this->assertSame('entregado', $this->unit('CNT01')->status->value);
    }

    public function test_handling_adds_up_to_the_full_rate_when_the_line_empties(): void
    {
        $pallet = $this->unit('PAL02');

        $this->deliver([$pallet->id], [$pallet->id => 1])->assertSessionHasNoErrors();
        $this->deliver([$pallet->id], [$pallet->id => 1])->assertSessionHasNoErrors();
        $this->deliver([$pallet->id], [$pallet->id => 1])->assertSessionHasNoErrors();

        $handling = Voucher::orderBy('id')->get()
            ->map(fn (Voucher $v) => $v->lines()->where('concept', 'manejo')->value('amount'))
            ->all();

        $this->assertSame(['3.33', '3.33', '3.34'], $handling);
        $this->assertSame('entregado', $pallet->fresh()->status->value);
    }

    public function test_invalid_piece_requests_are_rejected(): void
    {
        $pallet = $this->unit('PAL01');

        $this->deliver([$pallet->id], [$pallet->id => 481])->assertSessionHasErrors("pieces.{$pallet->id}");
        $this->deliver([$pallet->id], [$pallet->id => 0])->assertSessionHasErrors("pieces.{$pallet->id}");

        // Units without a piece count, or holding other units, only leave whole.
        $noCount = $this->unit('PAL03');
        $this->deliver([$noCount->id], [$noCount->id => 1])->assertSessionHasErrors("pieces.{$noCount->id}");

        $container = $this->unit('CNT01');
        $this->deliver([$container->id], [$container->id => 1])->assertSessionHasErrors("pieces.{$container->id}");

        $this->assertSame(0, Delivery::count());
    }

    public function test_cancelling_a_partial_home_delivery_returns_the_pieces(): void
    {
        $pallet = $this->unit('PAL01');
        $this->deliver([$pallet->id], [$pallet->id => 100])->assertSessionHasNoErrors();
        $this->deliver([$pallet->id], [$pallet->id => 50], ['type' => 'domicilio', 'destination_address' => 'Zona 4'])
            ->assertSessionHasNoErrors();
        $this->assertSame(150, $pallet->fresh()->delivered_pieces);

        $home = Delivery::latest('id')->firstOrFail();
        $this->actingAs($this->admin)->post(route('deliveries.cancel', $home))->assertSessionHasNoErrors();

        $pallet->refresh();
        $this->assertSame(100, $pallet->delivered_pieces);
        $this->assertSame('almacenado', $pallet->status->value);
        $this->assertSame('parcial', $this->receipt->fresh()->status->value);
    }

    public function test_accrual_only_counts_the_pieces_still_stored(): void
    {
        $pallet = $this->unit('PAL01');
        $this->deliver([$pallet->id], [$pallet->id => 120]);

        $line = collect(app(BillingService::class)->storageAccrual($this->receipt->fresh())['lines'])
            ->firstWhere('unit_id', $pallet->id);

        // Q25 for the whole pallet → 360/480 still pending.
        $this->assertSame(18.75, $line['amount']);
        $this->assertSame(360, $line['pieces']);
        $this->assertTrue($line['stored']);

        $this->actingAs($this->admin)->get(route('deliveries.create', $this->receipt))->assertOk();
        $this->actingAs($this->admin)->get(route('receipts.show', $this->receipt))->assertOk();
        $this->actingAs($this->admin)->get(route('deliveries.show', Delivery::firstOrFail()))->assertOk();
    }
}
