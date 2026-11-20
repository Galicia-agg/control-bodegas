<?php

namespace Tests\Feature;

use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Rate;
use App\Models\Receipt;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DeliveryService;
use App\Services\ReceptionService;
use App\Support\Permissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DeliveryRouteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Receipt $receipt;

    private Carrier $truck;

    private Carrier $moto;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 08:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create()->assignRole(Permissions::SUPER_ADMIN);
        Rate::create(['service' => 'domicilio', 'amount' => 150]);

        $this->receipt = app(ReceptionService::class)->register([
            'customer_id' => Customer::factory()->create()->id,
            'warehouse_id' => Warehouse::factory()->create()->id,
            'received_at' => '2026-10-01 08:00:00',
            'units' => array_fill(0, 5, ['type' => 'caja']),
        ], $this->admin);

        $this->truck = Carrier::create(['name' => 'Camión 1', 'kind' => 'propio', 'vehicle_plate' => 'C-123ABC']);
        $this->moto = Carrier::create(['name' => 'Moto 2', 'kind' => 'propio']);
    }

    private function homeDelivery(int $unitIndex, ?Carrier $carrier, string $at): Delivery
    {
        Carbon::setTestNow($at);
        $unit = $this->receipt->units()->orderBy('id')->skip($unitIndex)->firstOrFail();

        return app(DeliveryService::class)->register($this->receipt, [
            'unit_ids' => [$unit->id],
            'type' => 'domicilio',
            'recipient_name' => 'Cliente',
            'destination_address' => "Dirección {$unitIndex}",
            'carrier_id' => $carrier?->id,
        ], $this->admin);
    }

    public function test_lists_home_deliveries_of_the_day_grouped_by_carrier(): void
    {
        $late = $this->homeDelivery(0, $this->truck, '2026-10-10 15:00:00');
        $early = $this->homeDelivery(1, $this->truck, '2026-10-10 09:00:00');
        $this->homeDelivery(2, $this->moto, '2026-10-10 10:00:00');
        $this->homeDelivery(3, null, '2026-10-10 11:00:00');
        $this->homeDelivery(4, $this->truck, '2026-10-11 09:00:00'); // other day

        $this->actingAs($this->admin)
            ->get(route('deliveries.routes', ['date' => '2026-10-10']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('deliveries/Routes')
                ->where('filters.date', '2026-10-10')
                ->has('routes', 3)
                ->where('routes.0.carrier.name', 'Camión 1')
                ->has('routes.0.stops', 2)
                ->where('routes.0.stops.0.id', $early->id)
                ->where('routes.0.stops.1.id', $late->id)
                ->where('routes.0.pending', 2)
                ->where('routes.1.carrier.name', 'Moto 2')
                ->where('routes.2.carrier', null));
    }

    public function test_filters_by_carrier_and_skips_cancelled_and_pickups(): void
    {
        $kept = $this->homeDelivery(0, $this->truck, '2026-10-10 09:00:00');
        $cancelled = $this->homeDelivery(1, $this->truck, '2026-10-10 10:00:00');
        app(DeliveryService::class)->cancel($cancelled);
        $this->homeDelivery(2, $this->moto, '2026-10-10 10:00:00');

        $this->actingAs($this->admin)
            ->get(route('deliveries.routes', ['date' => '2026-10-10', 'carrier' => $this->truck->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('routes', 1)
                ->has('routes.0.stops', 1)
                ->where('routes.0.stops.0.id', $kept->id));
    }

    public function test_defaults_to_today_and_rejects_invalid_dates(): void
    {
        Carbon::setTestNow('2026-10-12 08:00:00');

        $this->actingAs($this->admin)
            ->get(route('deliveries.routes'))
            ->assertInertia(fn (Assert $page) => $page->where('filters.date', '2026-10-12')->has('routes', 0));

        $this->actingAs($this->admin)
            ->get(route('deliveries.routes', ['date' => '12/10/2026']))
            ->assertSessionHasErrors('date');
    }

    public function test_requires_permission_to_view_deliveries(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('deliveries.routes'))
            ->assertForbidden();
    }
}
