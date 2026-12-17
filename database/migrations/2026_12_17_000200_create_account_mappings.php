<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Account mapping for the management profit and loss (finance stage L2, 17 Des 2026): the restaurant line an Odoo
 * income or expense account goes to, when back office chose one other than the automatic line
 * (App\BackOffice\ProfitAndLoss::LINES). Only in the app; nothing is written to Odoo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('odoo_account_id');
            $table->string('line', 40);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'odoo_account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_mappings');
    }
};
