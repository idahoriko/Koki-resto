<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guests of the tenant for CRM: every QR order carries the guest's name and phone number, and the service station
 * adds what staff see at the table (age group, gender, kind of guest, notes). One guest per phone number per tenant,
 * across outlets and brands. The order keeps the name and number as given at that moment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('phone', 20); // 62…, digits only
            $table->string('name', 60);
            $table->string('age_group', 8)->nullable();
            $table->string('gender', 1)->nullable();
            $table->string('customer_type', 20)->nullable();
            $table->text('notes')->nullable();
            // Agreed to hear about promotions (UU PDP: given freely, kept with when).
            $table->timestamp('marketing_consent_at')->nullable();
            $table->foreignId('first_outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
            $table->timestamp('last_order_at')->nullable();
            $table->foreignId('profile_updated_by')->nullable()->constrained('staff_members')->nullOnDelete();
            $table->timestamp('profile_updated_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'phone']);
        });

        Schema::table('guest_orders', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('dining_table_id')->constrained()->nullOnDelete();
            $table->string('customer_name', 60)->nullable()->after('customer_id');
            $table->string('customer_phone', 20)->nullable()->after('customer_name');
        });
    }

    public function down(): void
    {
        Schema::table('guest_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn(['customer_name', 'customer_phone']);
        });
        Schema::dropIfExists('customers');
    }
};
