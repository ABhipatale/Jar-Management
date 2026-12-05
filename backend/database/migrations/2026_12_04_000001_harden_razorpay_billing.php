<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Razorpay hardening (additive only):
 *  - billing_orders remember the interval they were sold with, the Razorpay payment that paid them,
 *    a "needs review" note for support, and when we last asked Razorpay about them.
 *  - billing_payments remember refunds.
 *  - billing_events: every webhook event once (Razorpay delivers at least once, out of order).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_orders', function (Blueprint $table) {
            $table->string('interval', 10)->nullable()->after('amount');          // month | year, fixed at order time
            $table->string('razorpay_payment_id', 40)->nullable()->index()->after('razorpay_order_id');
            $table->string('review_note', 255)->nullable()->after('status');     // set = support should look at it
            $table->boolean('unverified')->default(false)->after('review_note'); // true = activated on signature while Razorpay API was down
            $table->timestamp('checked_at')->nullable()->after('unverified');   // last "ask Razorpay" (rate limit)
        });

        Schema::table('billing_payments', function (Blueprint $table) {
            $table->decimal('refunded_amount', 10, 2)->default(0)->after('amount');
            $table->string('status', 12)->default('paid')->after('refunded_amount'); // paid | refunded
        });

        Schema::create('billing_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 64)->nullable()->unique();   // X-Razorpay-Event-Id
            $table->string('event', 40);
            $table->string('razorpay_order_id', 40)->nullable()->index();
            $table->string('razorpay_payment_id', 40)->nullable();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            // processing | activated | repeat | needs_review | pending | failed | refunded | ignored
            $table->string('result', 20)->default('processing');
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_events');
        Schema::table('billing_payments', fn (Blueprint $t) => $t->dropColumn(['refunded_amount', 'status']));
        Schema::table('billing_orders', function (Blueprint $t) {
            $t->dropIndex(['razorpay_payment_id']);
            $t->dropColumn(['interval', 'razorpay_payment_id', 'review_note', 'unverified', 'checked_at']);
        });
    }
};
