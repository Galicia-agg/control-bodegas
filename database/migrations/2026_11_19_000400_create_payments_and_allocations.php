<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Customer payments that can cover a voucher partially or several vouchers at
 * once. Each voucher keeps the amount paid so far; the payment data that lived
 * on the voucher moves to its own payment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->string('folio', 20)->unique();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->timestamp('paid_at')->index();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('voucher_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });

        Schema::table('vouchers', function (Blueprint $table) {
            $table->decimal('paid_amount', 12, 2)->default(0)->after('total');
        });

        // Vouchers already paid become one payment each, applied in full.
        $paid = DB::table('vouchers')->where('status', 'pagado')->orderByRaw('coalesce(paid_at, issued_at)')->orderBy('id')->get();
        $now = now();

        foreach ($paid as $i => $voucher) {
            $paymentId = DB::table('payments')->insertGetId([
                'folio' => sprintf('PAG-%06d', $i + 1),
                'customer_id' => $voucher->customer_id,
                'user_id' => $voucher->collected_by ?? $voucher->user_id,
                'amount' => $voucher->total,
                'method' => $voucher->payment_method ?? 'efectivo',
                'reference' => $voucher->payment_reference,
                'paid_at' => $voucher->paid_at ?? $voucher->issued_at,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('payment_allocations')->insert([
                'payment_id' => $paymentId,
                'voucher_id' => $voucher->id,
                'amount' => $voucher->total,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('vouchers')->where('id', $voucher->id)->update(['paid_amount' => $voucher->total]);
        }

        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('collected_by');
            $table->dropColumn(['payment_method', 'payment_reference']);
        });
    }

    public function down(): void
    {
        Schema::table('vouchers', function (Blueprint $table) {
            $table->string('payment_method', 20)->nullable()->after('paid_at');
            $table->string('payment_reference', 100)->nullable()->after('payment_method');
            $table->foreignId('collected_by')->nullable()->after('payment_reference')->constrained('users')->nullOnDelete();
        });

        // Keep the last payment's data on each voucher; partial vouchers go back to pending.
        $last = DB::table('payment_allocations')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->orderBy('payments.paid_at')
            ->get(['payment_allocations.voucher_id', 'payments.method', 'payments.reference', 'payments.user_id']);

        foreach ($last as $row) {
            DB::table('vouchers')->where('id', $row->voucher_id)->update([
                'payment_method' => $row->method,
                'payment_reference' => $row->reference,
                'collected_by' => $row->user_id,
            ]);
        }

        DB::table('vouchers')->where('status', 'abonado')->update(['status' => 'pendiente']);

        Schema::table('vouchers', function (Blueprint $table) {
            $table->dropColumn('paid_amount');
        });

        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
    }
};
