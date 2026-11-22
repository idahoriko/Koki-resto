<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When staff recorded the input, which is later than created_at for inputs kept on a device without signal.
        // Stock counts order inputs by it (StockCountBaseline); existing rows were recorded when they arrived.
        Schema::table('submissions', function (Blueprint $table) {
            $table->timestamp('recorded_at')->nullable()->after('status');
            $table->index(['outlet_id', 'recorded_at']);
        });

        DB::table('submissions')->whereNull('recorded_at')->update(['recorded_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('submissions', function (Blueprint $table) {
            $table->dropIndex(['outlet_id', 'recorded_at']);
            $table->dropColumn('recorded_at');
        });
    }
};
