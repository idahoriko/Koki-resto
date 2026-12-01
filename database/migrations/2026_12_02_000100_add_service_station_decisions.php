<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS phase P3: the service station confirms a guest order at the table (maybe with fewer portions) or refuses it,
 * and marks dishes sold out for the rest of the day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_orders', function (Blueprint $table) {
            $table->foreignId('decided_by')->nullable()->after('location_accuracy_m')->constrained('staff_members')->nullOnDelete();
            $table->timestamp('decided_at')->nullable()->after('decided_by');
            $table->string('decision_note', 200)->nullable()->after('decided_at');
        });

        Schema::table('guest_order_lines', function (Blueprint $table) {
            // What the guest asked for; qty is what the service station confirmed.
            $table->unsignedInteger('ordered_qty')->nullable()->after('qty');
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->timestamp('sold_out_until')->nullable()->after('active');
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', fn (Blueprint $table) => $table->dropColumn('sold_out_until'));
        Schema::table('guest_order_lines', fn (Blueprint $table) => $table->dropColumn('ordered_qty'));
        Schema::table('guest_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['decided_at', 'decision_note']);
        });
    }
};
