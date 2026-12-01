<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * POS phase P4: each dish of a confirmed guest order shows on the kitchen or the bar screen (the station of its
 * menu category when ordered) until staff mark it out. prepared_at is what P5 sends to the table's bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->string('station', 16)->nullable()->after('note');
            $table->timestamp('prepared_at')->nullable()->after('station');
            $table->foreignId('prepared_by')->nullable()->after('prepared_at')->constrained('staff_members')->nullOnDelete();
        });

        // Lines kept before this change take the station of their menu category.
        DB::statement(<<<'SQL'
            UPDATE guest_order_lines SET station = COALESCE((
                SELECT menu_categories.station FROM menu_items
                JOIN menu_categories ON menu_categories.id = menu_items.menu_category_id
                WHERE menu_items.id = guest_order_lines.menu_item_id
            ), 'dapur')
            WHERE station IS NULL
        SQL);
    }

    public function down(): void
    {
        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('prepared_by');
            $table->dropColumn(['station', 'prepared_at']);
        });
    }
};
