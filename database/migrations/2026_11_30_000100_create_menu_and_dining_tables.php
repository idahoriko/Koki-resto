<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The outlet's restaurant cashier in Odoo (pos.config) and whether it shows prices with tax.
        // Filled by `php artisan odoo:sinkron-menu`.
        Schema::table('outlets', function (Blueprint $table) {
            $table->unsignedBigInteger('odoo_pos_config_id')->nullable()->after('odoo_pos_company_id');
            $table->boolean('pos_tax_included')->nullable()->after('odoo_pos_config_id');
        });

        // Odoo POS categories (pos.category). The station decides which screen prepares the items: kitchen or bar.
        Schema::create('menu_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('odoo_pos_category_id');
            $table->string('name');
            $table->integer('sequence')->default(0);
            $table->string('station', 16)->default('dapur');
            // Back office picked the station; a sync never overrides it.
            $table->boolean('station_set_by_user')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'odoo_pos_category_id']);
        });

        // An outlet's menu as its Odoo cashier sells it: price from the cashier's pricelist (before tax), the price
        // guests see (display_price, with or without tax like the cashier), taxes, and no-variant options with the
        // Odoo value ids an order line will need.
        Schema::create('menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_category_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('odoo_product_id');
            $table->unsignedBigInteger('odoo_template_id');
            $table->string('name');
            $table->decimal('price', 14, 2);
            $table->decimal('display_price', 14, 2);
            $table->json('taxes');
            $table->json('options');
            $table->integer('sequence')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->unique(['outlet_id', 'odoo_product_id']);
            $table->index(['tenant_id', 'outlet_id', 'active']);
        });

        // An outlet's tables (Odoo restaurant.table). qr_code is the only thing a guest's phone sends.
        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('odoo_table_id');
            $table->unsignedBigInteger('odoo_floor_id');
            $table->string('floor_name');
            $table->integer('number');
            $table->integer('seats')->default(1);
            $table->string('qr_code', 16)->unique();
            $table->boolean('active')->default(true);
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
            $table->unique(['outlet_id', 'odoo_table_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dining_tables');
        Schema::dropIfExists('menu_items');
        Schema::dropIfExists('menu_categories');
        Schema::table('outlets', function (Blueprint $table) {
            $table->dropColumn(['odoo_pos_config_id', 'pos_tax_included']);
        });
    }
};
