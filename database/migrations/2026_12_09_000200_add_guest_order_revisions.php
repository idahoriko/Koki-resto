<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Changing an order before the service station confirms it: the guest edits it from their phone while it waits
 * (revision counts the edits, so a waiter confirming an older version is stopped), and the waiter may add dishes or
 * portions at the table when confirming (added_by marks a line the waiter added).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_orders', function (Blueprint $table) {
            $table->unsignedSmallInteger('revision')->default(0)->after('status');
            $table->timestamp('revised_at')->nullable()->after('revision');
        });

        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->foreignId('added_by')->nullable()->after('note')->constrained('staff_members')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('added_by');
        });
        Schema::table('guest_orders', function (Blueprint $table) {
            $table->dropColumn(['revision', 'revised_at']);
        });
    }
};
