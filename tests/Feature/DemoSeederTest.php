<?php

namespace Tests\Feature;

use App\Models\Delivery;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_data_seeds_route_deliveries_over_several_days(): void
    {
        $this->seed(DatabaseSeeder::class);

        $days = Delivery::where('type', 'domicilio')->pluck('released_at')->map->toDateString()->unique();

        $this->assertGreaterThanOrEqual(40, Delivery::where('type', 'domicilio')->count());
        $this->assertGreaterThanOrEqual(4, $days->count());
        $this->assertSame(1, Delivery::where('status', 'cancelada')->count());
    }
}
