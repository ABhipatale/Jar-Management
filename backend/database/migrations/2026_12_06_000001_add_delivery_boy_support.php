<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery boy logins (users.role = 'delivery', created by the shop owner).
 *
 *  - companies.delivery_enabled: switched on per company by the super admin (off for everyone until then).
 *  - customers.delivery_user_id: the delivery boy who serves this customer. Empty = anyone may serve them,
 *    so a shop with one delivery boy needs no setup.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('delivery_enabled')->default(false)->after('temporary_enabled');
        });
        Schema::table('customers', function (Blueprint $table) {
            $table->foreignId('delivery_user_id')->nullable()->after('status')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_user_id');
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('delivery_enabled');
        });
    }
};
