<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cancelled guest orders and dishes, for the cancellations report: by the guest before the kitchen, refused by the
 * service station, cancelled by the kitchen or bar, at the cashier with a manager's PIN, or deleted straight in the
 * Odoo cashier. One row per cancellation; value is what the guest would have paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guest_order_cancellations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guest_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guest_order_line_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stage', 16);
            $table->string('name');
            $table->unsignedInteger('qty');
            $table->decimal('value', 14, 2);
            $table->string('reason', 200)->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('staff_members')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('staff_members')->nullOnDelete();
            $table->uuid('submission_id')->nullable();
            $table->timestamp('happened_at');
            $table->timestamps();

            $table->index(['tenant_id', 'outlet_id', 'happened_at']);
        });

        Schema::table('guest_order_lines', function (Blueprint $table) {
            // Every portion cancelled; qty goes down for a partial cancel, ordered_qty keeps what the guest asked.
            $table->timestamp('cancelled_at')->nullable()->after('prepared_by');
        });
    }

    public function down(): void
    {
        Schema::table('guest_order_lines', fn (Blueprint $table) => $table->dropColumn('cancelled_at'));
        Schema::dropIfExists('guest_order_cancellations');
    }
};
