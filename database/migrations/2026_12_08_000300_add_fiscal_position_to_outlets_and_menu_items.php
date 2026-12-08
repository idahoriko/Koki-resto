<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The cashier's default fiscal position (e.g. "Tanpa PB1"), sent with each table bill. menu_items.taxes become
        // the taxes the cashier puts on the bill after it; product_taxes keep the product's own, for new dishes.
        Schema::table('outlets', function (Blueprint $table) {
            $table->unsignedBigInteger('odoo_fiscal_position_id')->nullable()->after('odoo_pos_config_id');
        });
        Schema::table('menu_items', function (Blueprint $table) {
            $table->json('product_taxes')->nullable()->after('taxes');
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', fn (Blueprint $table) => $table->dropColumn('product_taxes'));
        Schema::table('outlets', fn (Blueprint $table) => $table->dropColumn('odoo_fiscal_position_id'));
    }
};
