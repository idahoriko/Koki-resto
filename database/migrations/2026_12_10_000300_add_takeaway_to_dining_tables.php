<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Take away: one QR per outlet at the cashier, kept in the app only (no Odoo table). Guests order from it like from a
 * table, but each order is its own bill and never takes a table (App\Ordering\TableOccupancy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->boolean('takeaway')->default(false)->after('number');
            // The take away QR has no Odoo table.
            $table->unsignedBigInteger('odoo_table_id')->nullable()->change();
            $table->unsignedBigInteger('odoo_floor_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropColumn('takeaway');
        });
    }
};
