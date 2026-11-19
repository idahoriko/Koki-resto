<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Filled by `php artisan odoo:sinkron-produk`. Rows from the seeder keep nulls: usable by every outlet.
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('purchasable')->default(true)->after('category');
            // Outlet companies that Odoo lets use this product; null = all.
            $table->json('odoo_company_ids')->nullable()->after('purchasable');
            // Cost per outlet company (Odoo's standard_price is per company); unit_cost is the fallback.
            $table->json('costs')->nullable()->after('unit_cost');
            $table->timestamp('synced_at')->nullable()->after('active');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['purchasable', 'odoo_company_ids', 'costs', 'synced_at']);
        });
    }
};
