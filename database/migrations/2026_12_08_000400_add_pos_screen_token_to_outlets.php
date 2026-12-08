<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The secret in the address the outlet's Odoo cashier reads table statuses from (/kasir/{token}/meja).
        Schema::table('outlets', function (Blueprint $table) {
            $table->string('pos_screen_token', 40)->nullable()->unique()->after('odoo_fiscal_position_id');
        });
    }

    public function down(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->dropUnique(['pos_screen_token']);
            $table->dropColumn('pos_screen_token');
        });
    }
};
