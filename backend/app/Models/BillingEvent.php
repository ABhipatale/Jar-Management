<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One Razorpay webhook event, stored once (dedupe) with what we did with it (for support). Not tenant-scoped. */
class BillingEvent extends Model
{
    protected $fillable = ['event_id', 'event', 'razorpay_order_id', 'razorpay_payment_id', 'company_id', 'result', 'note'];
}
