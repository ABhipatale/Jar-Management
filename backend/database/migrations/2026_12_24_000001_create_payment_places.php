<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where plan money went. The super admin keeps a list of "payment places" (Cash in office, PhonePe,
 * HDFC Bank ...) and picks one whenever a plan payment is received offline. Razorpay payments need
 * no place: they are shown as Razorpay. Older offline payments keep an empty place.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_places', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('billing_payments', function (Blueprint $table) {
            $table->foreignId('place_id')->nullable()->after('method')->constrained('payment_places')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('place_id');
        });
        Schema::dropIfExists('payment_places');
    }
};
