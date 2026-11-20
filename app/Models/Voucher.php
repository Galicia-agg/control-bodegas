<?php

namespace App\Models;

use App\Enums\VoucherStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $folio
 * @property string $total
 * @property string $paid_amount
 * @property-read float $balance
 * @property VoucherStatus $status
 * @property CarbonInterface $issued_at
 */
#[Fillable(['folio', 'receipt_id', 'delivery_id', 'customer_id', 'user_id', 'total', 'paid_amount', 'status', 'issued_at', 'paid_at'])]
class Voucher extends Model
{
    /**
     * @var list<string>
     */
    protected $appends = ['balance'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'status' => VoucherStatus::class,
            'issued_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Receipt, $this>
     */
    public function receipt(): BelongsTo
    {
        return $this->belongsTo(Receipt::class);
    }

    /**
     * @return BelongsTo<Delivery, $this>
     */
    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<PaymentAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    /**
     * What is still owed on the voucher.
     *
     * @return Attribute<float, never>
     */
    protected function balance(): Attribute
    {
        return Attribute::get(fn () => $this->status === VoucherStatus::Voided ? 0.0 : round((float) $this->total - (float) $this->paid_amount, 2));
    }

    /**
     * Vouchers that still have a balance to collect.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOutstanding(Builder $query): void
    {
        $query->whereIn('status', VoucherStatus::outstanding());
    }

    /**
     * Total still owed on the vouchers of the query.
     *
     * @param  Builder<self>  $query
     */
    public static function balanceOf(Builder $query): float
    {
        return round((float) $query->clone()->outstanding()->sum(DB::raw('total - paid_amount')), 2);
    }

    /**
     * @return HasMany<VoucherLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(VoucherLine::class);
    }

    /**
     * Limit the query to vouchers of receipts the user can access.
     *
     * @param  Builder<self>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('receipt_id', Receipt::query()->visibleTo($user)->select('receipts.id'));
    }
}
