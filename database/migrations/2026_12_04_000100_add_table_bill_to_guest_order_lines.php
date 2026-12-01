<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * POS phase P5: a dish marked out at the kitchen or bar goes on the table's bill in Odoo POS. bill_submission_id is
 * the queued Submission (type table_bill) that sends it; billed_at and the Odoo ids say it is on the bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->uuid('bill_submission_id')->nullable()->after('prepared_by')->index();
            $table->timestamp('billed_at')->nullable()->after('bill_submission_id');
            $table->unsignedBigInteger('odoo_order_id')->nullable()->after('billed_at');
            $table->unsignedBigInteger('odoo_line_id')->nullable()->after('odoo_order_id');
        });
    }

    public function down(): void
    {
        Schema::table('guest_order_lines', function (Blueprint $table) {
            $table->dropIndex(['bill_submission_id']);
            $table->dropColumn(['bill_submission_id', 'billed_at', 'odoo_order_id', 'odoo_line_id']);
        });
    }
};
