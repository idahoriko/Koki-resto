<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outlet shifts (17 Des 2026): the outlet's manager opens a shift when the outlet opens and closes it at the end of
 * the day; the shift report counts what happened in between. open_outlet_id is the outlet's id while the shift is
 * open and null once closed, so the unique index allows one open shift per outlet. close_warnings: what was still
 * open when the shift was closed (App\Shifts\OutletShifts::openItems).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outlet_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outlet_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('open_outlet_id')->nullable()->unique();
            $table->timestamp('opened_at');
            $table->foreignId('opened_by')->constrained('staff_members');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('staff_members');
            $table->string('close_note', 300)->nullable();
            $table->json('close_warnings')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'outlet_id', 'opened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outlet_shifts');
    }
};
