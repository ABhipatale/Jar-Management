<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

/**
 * What a delivery boy may see. They serve the customers assigned to them (customers.delivery_user_id)
 * and the customers nobody is assigned to; everyone else is hidden from them. For every other user
 * (owner, super admin, cron) nothing is limited.
 */
class DeliveryScope
{
    /** The logged-in delivery boy, or null for any other user. */
    public static function user(): ?User
    {
        $user = Auth::user();

        return $user instanceof User && $user->isDelivery() ? $user : null;
    }

    /** May the current user serve a customer who is assigned to $deliveryUserId (null = nobody)? */
    public static function sees(?int $deliveryUserId): bool
    {
        $user = self::user();

        return ! $user || $deliveryUserId === null || $deliveryUserId === (int) $user->id;
    }

    /** 404 when the current delivery boy may not serve this customer (their entry/payment would be refused). */
    public static function authorizeCustomer(int $customerId): void
    {
        if (! self::user()) {
            return;
        }
        $assigned = Customer::withTrashed()->whereKey($customerId)->value('delivery_user_id');
        abort_unless(self::sees($assigned === null ? null : (int) $assigned), 404);
    }
}
