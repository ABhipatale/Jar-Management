<?php

namespace App\Services;

use App\Support\CurrentCompany;

/**
 * One person's delivery day: what they gave and took back, and the money they collected.
 * Taken from the entries and payments they saved (created_by), so it needs nothing extra to record.
 */
class DeliverySummaryService
{
    public function forUser(int $userId, string $date): array
    {
        $tx = CurrentCompany::table('jar_transactions')
            ->whereNull('deleted_at')->where('created_by', $userId)->where('transaction_date', $date)
            ->selectRaw("COUNT(DISTINCT CASE WHEN transaction_type = 'given' THEN customer_id END) AS customers_served")
            ->selectRaw("COALESCE(SUM(CASE WHEN transaction_type = 'given' AND product = 'jar' THEN jar_quantity ELSE 0 END), 0) AS jars_given")
            ->selectRaw("COALESCE(SUM(CASE WHEN transaction_type = 'returned' AND product = 'jar' THEN jar_quantity ELSE 0 END), 0) AS jars_returned")
            ->selectRaw("COALESCE(SUM(CASE WHEN transaction_type = 'given' AND product = 'bottle' THEN jar_quantity ELSE 0 END), 0) AS bottles_given")
            ->selectRaw("COALESCE(SUM(CASE WHEN transaction_type = 'returned' AND product = 'bottle' THEN jar_quantity ELSE 0 END), 0) AS bottles_returned")
            ->selectRaw('COALESCE(SUM(amount), 0) AS amount')
            ->selectRaw('COALESCE(SUM(paid_amount + advance_amount), 0) AS entry_cash')
            ->selectRaw('COALESCE(SUM(udhari_amount), 0) AS udhari')
            ->first();

        $pay = CurrentCompany::table('payments')
            ->whereNull('deleted_at')->where('created_by', $userId)->where('payment_date', $date)
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_mode = 'cash' THEN amount ELSE 0 END), 0) AS cash")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_mode = 'upi' THEN amount ELSE 0 END), 0) AS upi")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_mode = 'bank' THEN amount ELSE 0 END), 0) AS bank")
            ->first();

        $entryCash = (float) $tx->entry_cash;
        $cash = round($entryCash + (float) $pay->cash, 2);
        $upi = round((float) $pay->upi, 2);
        $bank = round((float) $pay->bank, 2);

        return [
            'date' => $date,
            'customers_served' => (int) $tx->customers_served,
            'jars_given' => (int) $tx->jars_given,
            'jars_returned' => (int) $tx->jars_returned,
            'bottles_given' => (int) $tx->bottles_given,
            'bottles_returned' => (int) $tx->bottles_returned,
            'amount' => round((float) $tx->amount, 2),
            'udhari' => round((float) $tx->udhari, 2),
            // Money in hand: cash paid at delivery + cash payments; UPI and bank go straight to the owner's account.
            'cash' => $cash,
            'upi' => $upi,
            'bank' => $bank,
            'collected' => round($cash + $upi + $bank, 2),
        ];
    }
}
