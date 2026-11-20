<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partial deliveries per line: a unit can release only some of its pieces.
 * The unit keeps how many pieces already left, and each delivery records how
 * many pieces of each unit it took. Voucher unit prices get four decimals for
 * per-piece prices.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storage_units', function (Blueprint $table) {
            $table->unsignedInteger('delivered_pieces')->default(0)->after('pieces');
        });

        Schema::table('delivery_units', function (Blueprint $table) {
            $table->unsignedInteger('pieces')->nullable();
        });

        Schema::table('voucher_lines', function (Blueprint $table) {
            $table->decimal('unit_price', 12, 4)->change();
        });

        // Existing deliveries released whole units.
        DB::table('storage_units')->where('status', 'entregado')->whereNotNull('pieces')
            ->update(['delivered_pieces' => DB::raw('pieces')]);

        DB::table('delivery_units')
            ->whereIn('storage_unit_id', DB::table('storage_units')->whereNotNull('pieces')->select('id'))
            ->update(['pieces' => DB::raw('(select pieces from storage_units where storage_units.id = delivery_units.storage_unit_id)')]);
    }

    public function down(): void
    {
        Schema::table('voucher_lines', function (Blueprint $table) {
            $table->decimal('unit_price', 12, 2)->change();
        });

        Schema::table('delivery_units', function (Blueprint $table) {
            $table->dropColumn('pieces');
        });

        Schema::table('storage_units', function (Blueprint $table) {
            $table->dropColumn('delivered_pieces');
        });
    }
};
