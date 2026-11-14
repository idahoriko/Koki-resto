<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Local copy of open Odoo receipts (incoming stock.picking from confirmed POs), refreshed by
        // `php artisan odoo:sinkron-penerimaan`. Staff pick a delivery from this list; Odoo stays the source.
        Schema::create('expected_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('odoo_picking_id');
            $table->string('name');                 // WH/IN/00012
            $table->string('origin')->nullable();   // PO number, e.g. P00034
            $table->string('supplier')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->json('lines');                  // [{move_id, product_id, product, uom, ordered}]
            // Set once staff record this delivery, so a second phone cannot record it again.
            $table->foreignUuid('submission_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('synced_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'odoo_picking_id']);
            $table->index(['tenant_id', 'outlet_id', 'submission_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expected_receipts');
    }
};
