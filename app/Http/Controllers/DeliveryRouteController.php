<?php

namespace App\Http\Controllers;

use App\Enums\DeliveryStatus;
use App\Enums\DeliveryType;
use App\Models\Carrier;
use App\Models\Delivery;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Route sheet: home deliveries of a day, grouped by carrier (truck, motorcycle…).
 */
class DeliveryRouteController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'carrier' => ['nullable', 'integer'],
        ]);

        $date = isset($validated['date']) ? Carbon::createFromFormat('Y-m-d', $validated['date'])->startOfDay() : today();
        $carrier = isset($validated['carrier']) ? (int) $validated['carrier'] : null;

        $deliveries = Delivery::query()
            ->visibleTo($request->user())
            ->where('type', DeliveryType::Home)
            ->where('status', '!=', DeliveryStatus::Cancelled)
            ->whereBetween('released_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
            ->when($carrier, fn ($q) => $q->where('carrier_id', $carrier))
            ->with(['receipt:id,folio,customer_id', 'receipt.customer:id,name', 'carrier:id,name,kind,driver_name,vehicle_plate,phone'])
            ->withCount('units')
            ->orderBy('released_at')
            ->orderBy('id')
            ->get();

        $routes = $deliveries
            ->groupBy(fn (Delivery $d) => $d->carrier_id ?? 0)
            ->map(fn ($stops) => [
                'carrier' => $stops->first()->carrier,
                'stops' => $stops->values(),
                'units' => $stops->sum('units_count'),
                'pending' => $stops->filter(fn (Delivery $d) => $d->status !== DeliveryStatus::Delivered)->count(),
            ])
            // Named carriers first (alphabetically), unassigned deliveries last.
            ->sortBy(fn ($route) => $route['carrier'] ? '0'.mb_strtolower($route['carrier']->name) : '1')
            ->values();

        return Inertia::render('deliveries/Routes', [
            'routes' => $routes,
            'carriers' => Carrier::orderBy('name')->get(['id', 'name', 'vehicle_plate', 'is_active']),
            'filters' => ['date' => $date->toDateString(), 'carrier' => $carrier],
        ]);
    }
}
