<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Billing by hand while an outlet's cashier is not on Odoo 20 yet (Obonk Solo until 1 Jan 2027): back office switches
 * bills_to_odoo off, and orders confirmed meanwhile (guest_orders.manual_bill, fixed at confirmation) wait on the
 * cashier's recap instead of going on the Odoo bill. cashier_qty is how many portions of a line the cashier says are
 * on their bill: below qty, portions still to enter; above qty, portions cancelled since that must come off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->boolean('bills_to_odoo')->default(true)->after('qr_ordering');
        });

        Schema::table('guest_orders', function (Blueprint $table) {
            $table->boolean('manual_bill')->default(false)->after('status');
        });

        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->unsignedSmallInteger('cashier_qty')->nullable()->after('odoo_line_id');
            $table->timestamp('cashier_entered_at')->nullable()->after('cashier_qty');
            $table->foreignId('cashier_entered_by')->nullable()->after('cashier_entered_at')->constrained('staff_members')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cashier_entered_by');
            $table->dropColumn(['cashier_qty', 'cashier_entered_at']);
        });
        Schema::table('guest_orders', fn (Blueprint $table) => $table->dropColumn('manual_bill'));
        Schema::table('outlets', fn (Blueprint $table) => $table->dropColumn('bills_to_odoo'));
    }
};
