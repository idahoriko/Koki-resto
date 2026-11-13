<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Odoo 20 keeps Odoo 12's pattern: an operational company per outlet (stock, purchasing, cost)
        // and, where it exists, a separate POS company for sales (tax). Filled by `php artisan odoo:sinkron-outlet`.
        Schema::table('outlets', function (Blueprint $table) {
            $table->unsignedBigInteger('odoo_company_id')->nullable()->after('brand');
            $table->unsignedBigInteger('odoo_pos_company_id')->nullable()->after('odoo_company_id');
        });
    }

    public function down(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->dropColumn(['odoo_company_id', 'odoo_pos_company_id']);
        });
    }
};
