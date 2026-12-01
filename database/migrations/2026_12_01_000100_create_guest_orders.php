<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS phase P2: guests order from the QR on their table. An order waits for the service station (P3) before the
 * kitchen sees it, and its lines go to the table's bill in Odoo POS later (P5), so a line keeps everything Odoo
 * needs: product, price before tax, chosen option value ids, and a uuid of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            // Off until the outlet has someone confirming orders; until then the QR only shows the menu.
            $table->boolean('qr_ordering')->default(false)->after('pos_tax_included');
            // Where the outlet is: with it, orders are taken only from phones nearby (any internet, no outlet Wi-Fi).
            $table->decimal('latitude', 10, 7)->nullable()->after('qr_ordering');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            $table->unsignedSmallInteger('order_radius_m')->nullable()->after('longitude');
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->text('description')->nullable()->after('name');
        });

        Schema::create('guest_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_table_id')->constrained()->cascadeOnDelete();
            $table->uuid('client_ref')->unique();
            $table->string('status', 16)->default('waiting');
            $table->unsignedInteger('item_count');
            $table->decimal('total', 14, 2);
            // How far the phone said it was from the outlet; its coordinates are not kept.
            $table->unsignedInteger('distance_m')->nullable();
            $table->unsignedInteger('location_accuracy_m')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'outlet_id', 'status']);
        });

        Schema::create('guest_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('guest_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('odoo_product_id');
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->unsignedInteger('qty');
            $table->decimal('price', 14, 2);
            $table->decimal('display_price', 14, 2);
            $table->json('options');
            $table->string('note', 200)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guest_order_lines');
        Schema::dropIfExists('guest_orders');
        Schema::table('menu_items', fn (Blueprint $table) => $table->dropColumn('description'));
        Schema::table('outlets', fn (Blueprint $table) => $table->dropColumn(['qr_ordering', 'latitude', 'longitude', 'order_radius_m']));
    }
};
