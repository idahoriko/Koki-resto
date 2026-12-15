<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Siap saji": a dish out of the kitchen or bar waits for a waiter to take it to the table. served_at/by is when and
 * who tapped "Diantar"; only then does the dish reach the cashier (the cashier's recap, or the Odoo table bill).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->timestamp('served_at')->nullable()->after('prepared_by');
            $table->foreignId('served_by')->nullable()->after('served_at')->constrained('staff_members')->nullOnDelete();
        });

        // Dishes out before this screen existed already went to the cashier: they count as served when they came out,
        // so none leaves the cashier's recap. Who took them to the table is not known.
        DB::table('guest_order_lines')->whereNotNull('prepared_at')->whereNull('served_at')->update(['served_at' => DB::raw('prepared_at')]);
    }

    public function down(): void
    {
        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('served_by');
            $table->dropColumn('served_at');
        });
    }
};
