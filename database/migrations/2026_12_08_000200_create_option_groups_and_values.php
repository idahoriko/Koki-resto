<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The shared list of choices for dishes: Odoo no-variant attributes (doneness, sauce, quick notes) and their
        // values, copied by SyncMenu. multi: any number may be picked (display_type multi), else exactly one.
        Schema::create('option_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('odoo_attribute_id');
            $table->string('name');
            $table->boolean('multi')->default(false);
            $table->integer('sequence')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'odoo_attribute_id']);
        });

        Schema::create('option_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('option_group_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('odoo_value_id');
            $table->string('name');
            $table->integer('sequence')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'odoo_value_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('option_values');
        Schema::dropIfExists('option_groups');
    }
};
