<?php

namespace App\Services;

use App\Enums\DeliveryStatus;
use App\Enums\DeliveryType;
use App\Enums\PaymentMethod;
use App\Enums\ReceiptStatus;
use App\Enums\StorageUnitStatus;
use App\Enums\VoucherStatus;
use App\Models\Delivery;
use App\Models\Receipt;
use App\Models\StorageUnit;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type DeliveryData array{unit_ids: array<int, int|string>, pieces?: array<int|string, int|string|null>|null, type: string, recipient_name: string, recipient_document?: string|null, notes?: string|null, carrier_id?: int|string|null, destination_address?: string|null, destination_phone?: string|null, delivery_fee?: float|int|string|null, paid?: bool, payment_method?: string|null, payment_reference?: string|null}
 */
class DeliveryService
{
    public function __construct(
        private BillingService $billing,
        private PaymentService $payments,
    ) {}

    /**
     * Release units of a receipt to the customer (partial or total) and issue
     * the voucher that charges storage, handling and, for home deliveries,
     * the delivery fee.
     *
     * Storage stops accruing for the released units at this moment, so every
     * unit is charged exactly once, on the voucher of the delivery that takes
     * it out. Selecting a unit that holds others releases its contents too.
     *
     * @param  DeliveryData  $data
     */
    public function register(Receipt $receipt, array $data, User $user): Delivery
    {
        return DB::transaction(function () use ($receipt, $data, $user) {
            Receipt::whereKey($receipt->id)->lockForUpdate()->firstOrFail();

            $units = $receipt->units()->lockForUpdate()->get()->keyBy('id');
            $children = $units->groupBy('parent_id');
            $now = now();
            $home = $data['type'] === DeliveryType::Home->value;

            $selected = array_values(array_map('intval', $data['unit_ids']));
            $release = $this->expandSelection($units, $children, $selected);

            if ($release->isEmpty()) {
                throw ValidationException::withMessages(['unit_ids' => 'Selecciona al menos una unidad que siga almacenada.']);
            }

            $take = $this->piecesToTake($release, $children, $selected, $data['pieces'] ?? []);

            $billable = $release->filter(fn (StorageUnit $u) => ! $children->has($u->id))->values();
            $lines = $this->billing->releaseLines(
                $receipt,
                $billable,
                $now,
                $home,
                isset($data['delivery_fee']) && $data['delivery_fee'] !== '' ? (float) $data['delivery_fee'] : null,
                $take,
            );

            $delivery = Delivery::create([
                'folio' => $this->nextFolio(Delivery::class, 'ENT'),
                'receipt_id' => $receipt->id,
                'user_id' => $user->id,
                'carrier_id' => $home ? ($data['carrier_id'] ?? null) : null,
                'type' => $data['type'],
                'status' => $home ? DeliveryStatus::Scheduled : DeliveryStatus::Delivered,
                'recipient_name' => $data['recipient_name'],
                'recipient_document' => $data['recipient_document'] ?? null,
                'destination_address' => $home ? ($data['destination_address'] ?? null) : null,
                'destination_phone' => $home ? ($data['destination_phone'] ?? null) : null,
                'released_at' => $now,
                'completed_at' => $home ? null : $now,
                'notes' => $data['notes'] ?? null,
            ]);

            $delivery->units()->attach($release->mapWithKeys(fn (StorageUnit $u) => [$u->id => ['pieces' => $take[$u->id] ?? null]])->all());

            foreach ($release as $unit) {
                $pieces = $take[$unit->id] ?? null;

                if ($pieces !== null && $pieces < $unit->remaining_pieces) {
                    // Partial: the rest of the line stays in the warehouse.
                    $unit->update(['delivered_pieces' => $unit->delivered_pieces + $pieces]);

                    continue;
                }

                $unit->update([
                    'status' => StorageUnitStatus::Delivered,
                    'delivered_at' => $now,
                    'delivered_pieces' => $unit->pieces ?? 0,
                ]);
            }

            $this->closeEmptyParents($units, $children, $now);
            $this->refreshReceiptStatus($receipt, $units);

            $total = round(array_sum(array_column($lines, 'amount')), 2);
            $voucher = Voucher::create([
                'folio' => $this->nextFolio(Voucher::class, 'COB'),
                'receipt_id' => $receipt->id,
                'delivery_id' => $delivery->id,
                'customer_id' => $receipt->customer_id,
                'user_id' => $user->id,
                'total' => $total,
                // Nothing to charge (e.g. within free days and no handling rate): settled already.
                'status' => $total > 0 ? VoucherStatus::Pending : VoucherStatus::Paid,
                'issued_at' => $now,
                'paid_at' => $total > 0 ? null : $now,
            ]);

            foreach ($lines as $line) {
                $voucher->lines()->create($line);
            }

            if (($data['paid'] ?? false) && $total > 0) {
                $this->payments->collect(
                    $receipt->customer,
                    $total,
                    PaymentMethod::from($data['payment_method'] ?? PaymentMethod::Cash->value),
                    $data['payment_reference'] ?? null,
                    $user,
                    $voucher,
                );
            }

            return $delivery;
        });
    }

    /**
     * Move a home delivery forward: scheduled → on route → delivered.
     */
    public function advance(Delivery $delivery, DeliveryStatus $to, ?string $recipient = null, ?string $proofNote = null): void
    {
        $allowed = match ($delivery->status) {
            DeliveryStatus::Scheduled => DeliveryStatus::OnRoute,
            DeliveryStatus::OnRoute => DeliveryStatus::Delivered,
            default => null,
        };

        if ($delivery->type !== DeliveryType::Home || $allowed !== $to) {
            throw ValidationException::withMessages(['status' => 'La entrega no puede pasar a ese estado.']);
        }

        $delivery->update([
            'status' => $to,
            'completed_at' => $to === DeliveryStatus::Delivered ? now() : null,
            'recipient_name' => $to === DeliveryStatus::Delivered && $recipient ? $recipient : $delivery->recipient_name,
            'proof_note' => $to === DeliveryStatus::Delivered ? $proofNote : $delivery->proof_note,
        ]);
    }

    /**
     * Cancel a home delivery that has not reached the customer: the units go
     * back to storage and its voucher is voided. A paid voucher blocks it.
     */
    public function cancel(Delivery $delivery): void
    {
        DB::transaction(function () use ($delivery) {
            $delivery = Delivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            $voucher = $delivery->voucher;

            if ($delivery->type !== DeliveryType::Home || ! in_array($delivery->status, [DeliveryStatus::Scheduled, DeliveryStatus::OnRoute], true)) {
                throw ValidationException::withMessages(['status' => 'Solo se pueden cancelar entregas a domicilio programadas o en ruta.']);
            }

            if ($voucher !== null && (float) $voucher->paid_amount > 0) {
                throw ValidationException::withMessages(['status' => 'El comprobante ya tiene pagos registrados; no se puede cancelar la entrega.']);
            }

            $receipt = $delivery->receipt;
            $units = $receipt->units()->lockForUpdate()->get()->keyBy('id');
            $children = $units->groupBy('parent_id');

            $released = DB::table('delivery_units')->where('delivery_id', $delivery->id)->pluck('pieces', 'storage_unit_id');

            foreach ($released as $unitId => $pieces) {
                $unit = $units[$unitId];
                $unit->update([
                    'status' => StorageUnitStatus::Stored,
                    'delivered_at' => null,
                    'delivered_pieces' => $pieces === null ? 0 : max(0, $unit->delivered_pieces - (int) $pieces),
                ]);
            }

            // A container closed automatically reopens when any content returns.
            do {
                $reopened = false;

                foreach ($units as $unit) {
                    if ($unit->status === StorageUnitStatus::Delivered
                        && $children->has($unit->id)
                        && $children[$unit->id]->contains(fn (StorageUnit $c) => $c->status === StorageUnitStatus::Stored)) {
                        $unit->update(['status' => StorageUnitStatus::Stored, 'delivered_at' => null]);
                        $reopened = true;
                    }
                }
            } while ($reopened);

            $voucher?->update(['status' => VoucherStatus::Voided]);
            $delivery->update(['status' => DeliveryStatus::Cancelled]);
            $this->refreshReceiptStatus($receipt, $units);
        });
    }

    /**
     * Stored units selected plus the stored units they contain.
     *
     * @param  Collection<int, StorageUnit>  $units
     * @param  Collection<int|string, EloquentCollection<int, StorageUnit>>  $children
     * @param  list<int>  $ids
     * @return Collection<int, StorageUnit>
     */
    private function expandSelection(Collection $units, Collection $children, array $ids): Collection
    {
        $selected = [];

        $add = function (StorageUnit $unit) use (&$add, &$selected, $children): void {
            if ($unit->status !== StorageUnitStatus::Stored || isset($selected[$unit->id])) {
                return;
            }

            $selected[$unit->id] = $unit;

            foreach ($children->get($unit->id, collect()) as $child) {
                $add($child);
            }
        };

        foreach ($ids as $id) {
            if (! $units->has($id)) {
                throw ValidationException::withMessages(['unit_ids' => 'Una de las unidades no pertenece a este ingreso.']);
            }

            $add($units[$id]);
        }

        return collect(array_values($selected));
    }

    /**
     * How many pieces of each released unit leave.
     *
     * A line ticked directly, without contents and with a piece count, may
     * release only part of its remaining pieces; everything else leaves whole
     * (its remaining pieces). Units without a piece count map to null.
     *
     * @param  Collection<int, StorageUnit>  $release
     * @param  Collection<int|string, EloquentCollection<int, StorageUnit>>  $children
     * @param  list<int>  $selected
     * @param  array<int|string, int|string|null>  $requested
     * @return array<int, int|null>
     */
    private function piecesToTake(Collection $release, Collection $children, array $selected, array $requested): array
    {
        $take = [];

        foreach ($release as $unit) {
            $take[$unit->id] = $unit->remaining_pieces;
            $value = $requested[$unit->id] ?? null;

            if ($value === null || $value === '' || ! in_array($unit->id, $selected, true)) {
                continue;
            }

            $value = (int) $value;
            $key = "pieces.{$unit->id}";

            if ($unit->pieces === null || $children->has($unit->id)) {
                throw ValidationException::withMessages([$key => "La unidad {$unit->code} solo puede entregarse completa."]);
            }

            if ($value < 1 || $value > $unit->remaining_pieces) {
                throw ValidationException::withMessages([$key => "La unidad {$unit->code} tiene {$unit->remaining_pieces} pieza(s) disponibles."]);
            }

            $take[$unit->id] = $value;
        }

        return $take;
    }

    /**
     * A unit whose contents have all left is closed with them.
     *
     * @param  Collection<int, StorageUnit>  $units
     * @param  Collection<int|string, EloquentCollection<int, StorageUnit>>  $children
     */
    private function closeEmptyParents(Collection $units, Collection $children, mixed $at): void
    {
        do {
            $closed = false;

            foreach ($units as $unit) {
                if ($unit->status === StorageUnitStatus::Stored
                    && $children->has($unit->id)
                    && $children[$unit->id]->every(fn (StorageUnit $c) => $c->status === StorageUnitStatus::Delivered)) {
                    $unit->update(['status' => StorageUnitStatus::Delivered, 'delivered_at' => $at]);
                    $closed = true;
                }
            }
        } while ($closed);
    }

    /**
     * @param  Collection<int, StorageUnit>  $units
     */
    private function refreshReceiptStatus(Receipt $receipt, Collection $units): void
    {
        $delivered = $units->filter(fn (StorageUnit $u) => $u->status === StorageUnitStatus::Delivered)->count();
        $started = $units->contains(fn (StorageUnit $u) => $u->delivered_pieces > 0);

        $receipt->update(['status' => match (true) {
            $delivered === 0 && ! $started => ReceiptStatus::Active,
            $delivered === $units->count() => ReceiptStatus::Finished,
            default => ReceiptStatus::Partial,
        }]);
    }

    /**
     * @param  class-string<Delivery|Voucher>  $model
     */
    private function nextFolio(string $model, string $prefix): string
    {
        $last = $model::lockForUpdate()->latest('id')->value('folio');
        $number = $last ? ((int) substr($last, -6)) + 1 : 1;

        return sprintf('%s-%06d', $prefix, $number);
    }
}
