<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Local copy of Odoo suppliers (res.partner with supplier_rank > 0), refreshed by
        // `php artisan odoo:sinkron-supplier`. Purchasing picks one when approving a request.
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('odoo_partner_id');
            $table->string('name');
            // Outlet companies that Odoo lets buy from this supplier (shared partners appear in all of them).
            $table->json('odoo_company_ids');
            $table->timestamp('synced_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'odoo_partner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suppliers');
    }
};
