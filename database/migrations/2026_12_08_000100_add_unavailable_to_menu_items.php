<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The outlet's manager made the dish unavailable until they reopen it (Kelola menu), unlike sold_out_until,
        // which ends with the day. Only in the app: the Odoo cashier keeps the dish.
        Schema::table('menu_items', function (Blueprint $table) {
            $table->timestamp('unavailable_at')->nullable()->after('sold_out_until');
            $table->foreignId('unavailable_by')->nullable()->after('unavailable_at')->constrained('staff_members')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('unavailable_by');
            $table->dropColumn('unavailable_at');
        });
    }
};
