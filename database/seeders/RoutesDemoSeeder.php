<?php

namespace Database\Seeders;

use App\Enums\DeliveryStatus;
use App\Models\Carrier;
use App\Models\Customer;
use App\Models\Receipt;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\DeliveryService;
use App\Services\ReceptionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Demo home deliveries spread over the last days and several carriers, to see
 * the route sheet (Rutas) with real volume. Additive: it does not touch
 * existing data and skips itself if it already ran.
 */
class RoutesDemoSeeder extends Seeder
{
    private const string MARKER = 'Carga demo para rutas';

    /**
     * [carrier key, hour, address, recipient, phone].
     *
     * @var list<array{0: string|null, 1: string, 2: string, 3: string, 4: string}>
     */
    private const array STOPS = [
        ['camion1', '07:30', '6a Avenida 12-34, Zona 10, Ciudad de Guatemala', 'Boutique Aurora', '2366-7788'],
        ['camion1', '09:15', 'Calzada Roosevelt 22-43, Zona 11, Ciudad de Guatemala', 'Ferretería El Martillo', '2477-1020'],
        ['camion1', '11:40', 'Boulevard Los Próceres 18-50, Zona 10', 'Distribuidora Central', '2385-6400'],
        ['camion2', '08:00', 'Calzada San Juan 30-10, Zona 7, Ciudad de Guatemala', 'Almacén La Económica', '2440-3311'],
        ['camion2', '10:20', 'Km 15.5 Carretera a El Salvador, Santa Catarina Pinula', 'Hotel Vista Real', '6644-1200'],
        ['camion2', '13:45', 'Avenida Petapa 45-20, Zona 12, Ciudad de Guatemala', 'Supermercado Don Pepe', '2479-8800'],
        ['fletes', '09:00', '4a Calle 3-15, Zona 1, Antigua Guatemala', 'Café Antigua, S.A.', '7832-4455'],
        ['fletes', '14:30', 'Km 18 Carretera a Chimaltenango, Mixco', 'Textiles Mixco', '2436-7070'],
        ['moto', '08:45', '7a Avenida 5-10, Zona 4, Ciudad de Guatemala', 'Oficinas Torre Cuatro', '2331-2020'],
        ['moto', '12:10', '12 Calle 1-25, Zona 10, Edificio Géminis', 'Consultorio Dr. Morales', '2335-9090'],
        [null, '15:00', 'Diagonal 6 10-01, Zona 10, Ciudad de Guatemala', 'Restaurante La Estancia', '2363-4141'],
    ];

    public function run(ReceptionService $reception, DeliveryService $deliveries): void
    {
        if (Receipt::where('notes', self::MARKER)->exists()) {
            $this->command->info('RoutesDemoSeeder ya se ejecutó; no se agregan datos.');

            return;
        }

        $user = User::role('Administrador')->first() ?? User::firstOrFail();
        $warehouse = Warehouse::orderBy('id')->firstOrFail();
        $customers = Customer::orderBy('id')->take(3)->get();

        $carriers = [
            'camion1' => Carrier::firstOrCreate(['name' => 'Camión 01'], ['kind' => 'propio', 'driver_name' => 'Pedro Gómez', 'vehicle_plate' => 'C-123ABC', 'phone' => '5555-1010']),
            'camion2' => Carrier::firstOrCreate(['name' => 'Camión 02'], ['kind' => 'propio', 'driver_name' => 'Mario Ajú', 'vehicle_plate' => 'C-789GHI', 'phone' => '5555-3030']),
            'fletes' => Carrier::firstOrCreate(['name' => 'Fletes Rápidos, S.A.'], ['kind' => 'externo', 'driver_name' => 'Luis Castillo', 'vehicle_plate' => 'C-456DEF', 'phone' => '5555-2020']),
            'moto' => Carrier::firstOrCreate(['name' => 'Moto 01'], ['kind' => 'propio', 'driver_name' => 'Kevin Tun', 'vehicle_plate' => 'M-321JKL', 'phone' => '5555-4040']),
        ];

        $days = [3, 2, 1, 0];
        $perReceipt = (int) ceil(count(self::STOPS) * count($days) / $customers->count());

        // One receipt per customer, full of boxes ready to be delivered.
        $receipts = $customers->map(fn (Customer $customer, int $i) => $reception->register([
            'customer_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'duca' => sprintf('4-2026-9%05d', $i + 1),
            'carrier' => 'Maersk',
            'origin' => 'Manzanillo, Panamá (Puerto Santo Tomás)',
            'received_at' => now()->subDays(15)->setTime(8, 0)->toDateTimeString(),
            'notes' => self::MARKER,
            'units' => array_fill(0, $perReceipt, ['type' => 'caja', 'description' => 'Mercadería para distribución', 'pieces' => 12, 'weight_kg' => 35]),
        ], $user))->values();

        $realNow = Carbon::now();

        try {
            $n = 0;

            foreach ($days as $daysAgo) {
                foreach (self::STOPS as $i => [$carrierKey, $hour, $address, $recipient, $phone]) {
                    [$h, $m] = array_map('intval', explode(':', $hour));
                    $at = $realNow->copy()->subDays($daysAgo)->setTime($h, $m);

                    $receipt = $receipts[$n % $receipts->count()];
                    $unitId = $receipt->units()->where('status', 'almacenado')->orderBy('id')->value('id');
                    $n++;

                    Carbon::setTestNow($at);
                    $delivery = $deliveries->register($receipt, [
                        'unit_ids' => [$unitId],
                        'type' => 'domicilio',
                        'recipient_name' => $recipient,
                        'destination_address' => $address,
                        'destination_phone' => $phone,
                        'carrier_id' => $carrierKey ? $carriers[$carrierKey]->id : null,
                    ], $user);

                    if ($daysAgo > 0) {
                        // Past days: one cancelled stop, the rest delivered.
                        if ($daysAgo === 2 && $i === 5) {
                            $deliveries->cancel($delivery);

                            continue;
                        }

                        Carbon::setTestNow($at->copy()->addMinutes(20));
                        $deliveries->advance($delivery, DeliveryStatus::OnRoute);
                        Carbon::setTestNow($at->copy()->addMinutes(75));
                        $deliveries->advance($delivery->fresh(), DeliveryStatus::Delivered, $recipient, 'Recibido conforme.');
                    } elseif ($i % 3 === 0) {
                        Carbon::setTestNow($at->copy()->addMinutes(20));
                        $deliveries->advance($delivery, DeliveryStatus::OnRoute);
                        Carbon::setTestNow($at->copy()->addMinutes(75));
                        $deliveries->advance($delivery->fresh(), DeliveryStatus::Delivered, $recipient, 'Recibido conforme.');
                    } elseif ($i % 3 === 1) {
                        Carbon::setTestNow($at->copy()->addMinutes(20));
                        $deliveries->advance($delivery, DeliveryStatus::OnRoute);
                    }
                    // $i % 3 === 2 today: stays "programada".
                }
            }
        } finally {
            Carbon::setTestNow();
        }

        $this->command->info(sprintf('RoutesDemoSeeder: %d entregas a domicilio en %d días.', $n, count($days)));
    }
}
