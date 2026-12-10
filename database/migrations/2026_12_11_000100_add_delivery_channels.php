<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ojol orders (GrabFood, GoFood, ShopeeFood): one QR per platform per outlet, scanned by staff to enter the platform's
 * order at that platform's prices (App\Ordering\ChannelPrices, imported from the Odoo 12 pricelists by koki:harga-ojol).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->string('channel', 20)->nullable()->after('takeaway');
        });
        Schema::table('guest_orders', function (Blueprint $table) {
            $table->string('channel', 20)->nullable()->after('dining_table_id');
        });
        Schema::create('channel_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            $table->decimal('price', 14, 2);
            $table->json('extras')->nullable();
            $table->timestamps();
            $table->unique(['menu_item_id', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_prices');
        Schema::table('guest_orders', fn (Blueprint $table) => $table->dropColumn('channel'));
        Schema::table('dining_tables', fn (Blueprint $table) => $table->dropColumn('channel'));
    }
};
