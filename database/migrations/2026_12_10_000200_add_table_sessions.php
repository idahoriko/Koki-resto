<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A table in use (App\Ordering\TableOccupancy): from the first confirmed order until every bill is paid, the guests
 * moved to another table, or the outlet's manager unlocked it. Orders at the table go on one bill unless the waiter
 * splits them; each bill is one Odoo POS order (odoo_order_uuid) or one bill the cashier copies by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('table_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_table_id')->constrained()->cascadeOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 20)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('staff_members')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('staff_members')->nullOnDelete();
            $table->string('close_note', 200)->nullable();
            $table->timestamps();
            $table->index(['dining_table_id', 'closed_at']);
            $table->index(['outlet_id', 'closed_at']);
        });

        Schema::create('table_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('table_session_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->uuid('uuid')->unique();
            $table->string('odoo_order_uuid', 64)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('staff_members')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('guest_orders', function (Blueprint $table) {
            $table->foreignId('table_bill_id')->nullable()->after('dining_table_id')->constrained()->nullOnDelete();
            // The table whose QR the guest ordered from, kept when the guests move, so their phone still finds the order.
            $table->foreignId('ordered_table_id')->nullable()->after('table_bill_id')->constrained('dining_tables')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('guest_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ordered_table_id');
            $table->dropConstrainedForeignId('table_bill_id');
        });
        Schema::dropIfExists('table_bills');
        Schema::dropIfExists('table_sessions');
    }
};
