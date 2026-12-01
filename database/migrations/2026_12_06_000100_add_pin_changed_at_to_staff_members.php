<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A staff session started before this moment is ended (EnsureStaffSignedIn), so a new PIN locks out
        // whoever used the old one. Null for staff whose PIN was set before this column existed.
        Schema::table('staff_members', function (Blueprint $table) {
            $table->timestamp('pin_changed_at')->nullable()->after('pin_hash');
        });
    }

    public function down(): void
    {
        Schema::table('staff_members', function (Blueprint $table) {
            $table->dropColumn('pin_changed_at');
        });
    }
};
