<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen and bar tickets on Bluetooth receipt printers instead of the kitchen and bar screens (16 Des 2026).
 * outlets.kitchen_tickets: the outlet prints; guest_orders.kitchen_tickets: fixed when the order was confirmed.
 * devices.print_stations: the stations whose tickets this device prints; printer_status: what its page last reported.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guest_order_id')->constrained()->cascadeOnDelete();
            $table->string('station', 16);
            $table->string('kind', 16);
            $table->json('payload');
            $table->timestamp('printed_at')->nullable();
            $table->foreignId('printed_by')->nullable()->constrained('devices')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'outlet_id', 'station', 'printed_at']);
        });

        Schema::table('outlets', function (Blueprint $table) {
            $table->boolean('kitchen_tickets')->default(false);
        });
        Schema::table('guest_orders', function (Blueprint $table) {
            $table->boolean('kitchen_tickets')->default(false);
        });
        Schema::table('devices', function (Blueprint $table) {
            $table->json('print_stations')->nullable();
            $table->json('printer_status')->nullable();
            $table->timestamp('printer_seen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', fn (Blueprint $table) => $table->dropColumn(['print_stations', 'printer_status', 'printer_seen_at']));
        Schema::table('guest_orders', fn (Blueprint $table) => $table->dropColumn('kitchen_tickets'));
        Schema::table('outlets', fn (Blueprint $table) => $table->dropColumn('kitchen_tickets'));
        Schema::dropIfExists('kitchen_tickets');
    }
};
