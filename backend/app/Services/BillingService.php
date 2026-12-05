<?php

namespace App\Services;

use App\Models\BillingEvent;
use App\Models\BillingOrder;
use App\Models\BillingPayment;
use App\Models\Company;
use App\Models\Plan;
use App\Models\User;
use App\Support\CurrentCompany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Plan payments as one-time Razorpay Orders. Nothing renews by itself: the company pays again for
 * each month/year (paying early adds the time on top).
 *
 * One gate, three ways in. settle() is the ONLY place that turns money into plan time. It is reached from:
 *  1. verify()  – the app's Checkout handler sent back payment id + signature;
 *  2. webhook() – Razorpay's payment.authorized / payment.captured / order.paid events;
 *  3. check()   – we ask Razorpay "was this order paid?" (page open, confirm failed, admin button).
 * So a payment still activates when the popup, the network OR the webhook fails.
 *
 * settle() only activates a payment that is captured (it captures an authorized one itself, with our
 * amount), for our order, in INR, for exactly our amount. Anything odd is flagged on the order
 * (review_note) for support instead of throwing, so the webhook never answers 4xx/5xx for it.
 * Activation locks the company row, then the order row: running twice (webhook + verify, retries)
 * adds the time once; two different paid orders add up.
 */
class BillingService
{
    private const API = 'https://api.razorpay.com/v1';

    /** Don't ask Razorpay about the same order more often than this (seconds), except the admin button. */
    private const CHECK_EVERY = 15;

    /** An open order for the same plan and price is reused for this long (two taps / two tabs = one order). */
    private const REUSE_MINUTES = 30;

    /** review_note prefix of an order activated on the signature alone (Razorpay API was down). */
    private const UNVERIFIED = 'activated on signature only';

    public function enabled(): bool
    {
        return (bool) (config('services.razorpay.key_id') && config('services.razorpay.key_secret'));
    }

    private function api(int $timeout = 20): PendingRequest
    {
        return Http::withBasicAuth(config('services.razorpay.key_id'), config('services.razorpay.key_secret'))
            ->acceptJson()->asJson()->timeout($timeout);
    }

    /** Create-style call: any failure is shown to the user as "could not start payment". */
    private function call(string $method, string $path, array $data = []): array
    {
        $res = $this->rzp($method, $path, $data, 20);
        if (! $res || $res->failed() || ! is_array($res->json())) {
            Log::warning("Razorpay {$method} {$path} failed: ".($res?->body() ?? 'unreachable'));
            throw ValidationException::withMessages(['payment' => __('पेमेंट सुरू करता आले नाही. कृपया थोड्या वेळाने पुन्हा प्रयत्न करा.')]);
        }

        return $res->json();
    }

    /** Raw call. null = Razorpay unreachable or broken (network error, timeout, 5xx); a 4xx comes back as is. */
    private function rzp(string $method, string $path, array $data = [], int $timeout = 8): ?Response
    {
        try {
            $res = $this->api($timeout)->{$method}(self::API.$path, $data);
        } catch (ConnectionException $e) {
            Log::warning("Razorpay {$method} {$path} unreachable: ".$e->getMessage());

            return null;
        }

        return $res->serverError() ? null : $res;
    }

    private static function paise(float $rupees): int
    {
        return (int) round($rupees * 100);
    }

    // ---------------------------------------------------------------- 1. start a payment

    /**
     * Start a one-time payment for one period of the plan. Returns what Checkout needs
     * (mode "checkout"), or mode "already_paid" when an earlier order turned out to be paid.
     */
    public function order(Plan $plan, User $user): array
    {
        if (! $this->enabled()) {
            throw ValidationException::withMessages(['payment' => __('ऑनलाइन पेमेंट लवकरच सुरू होईल. आत्ता प्लॅनसाठी कृपया सपोर्टशी संपर्क करा.')]);
        }
        $company = CurrentCompany::get();

        // A UPI payment may have finished after the app was closed: don't make them pay twice.
        $done = $this->checkCompany(limit: 1, timeout: 4);
        if ($done['result'] === 'activated') {
            $earlier = $done['plan'] ?? null;
            $message = $earlier && $earlier->id !== $plan->id
                ? __('तुमचे आधीचे :earlier पेमेंट मिळाले आणि प्लॅन :date पर्यंत वाढवला आहे. हवा असल्यास :chosen प्लॅनही घेऊ शकता.', [
                    'earlier' => $this->planLabel($earlier),
                    'date' => $done['company']->expires_at->format('d/m/Y'),
                    'chosen' => $this->planLabel($plan),
                ])
                : $this->paidMessage($done['company']);

            return ['mode' => 'already_paid', 'message' => $message,
                'expires_at' => $done['company']->expires_at->toDateString()];
        }

        $paise = self::paise($plan->price);
        if ($paise < 100) { // Razorpay's minimum is ₹1
            throw ValidationException::withMessages(['payment' => __('पेमेंट सुरू करता आले नाही. कृपया थोड्या वेळाने पुन्हा प्रयत्न करा.')]);
        }

        // Same plan, same price, still open and recent: reuse it. Razorpay refuses a second payment on a
        // paid order, so two taps or two tabs can never both be charged.
        $order = BillingOrder::where('plan_id', $plan->id)->where('status', 'created')->whereNull('review_note')
            ->where('created_at', '>=', now()->subMinutes(self::REUSE_MINUTES))->latest('id')->get()
            ->first(fn (BillingOrder $o) => self::paise($o->amount) === $paise && $o->interval === $plan->interval);

        if (! $order) {
            $ro = $this->call('post', '/orders', [
                'amount' => $paise,
                'currency' => 'INR',
                'receipt' => 'c'.$company->id.'-p'.$plan->id.'-'.now()->timestamp,
                'notes' => ['company_id' => (string) $company->id, 'plan_id' => (string) $plan->id],
            ]);
            $order = BillingOrder::create([
                'plan_id' => $plan->id,
                'user_id' => $user->id,
                'razorpay_order_id' => $ro['id'],
                'amount' => $plan->price,
                'interval' => $plan->interval, // the period sold is fixed now, even if the plan is edited later
            ]);
        }

        return [
            'mode' => 'checkout',
            'key_id' => config('services.razorpay.key_id'),
            'order_id' => $order->razorpay_order_id,
            'amount' => $paise,
            'currency' => 'INR',
            'name' => $company->name,
            'description' => $plan->name.' – ₹'.number_format($plan->price, 0),
            'prefill' => array_filter(['name' => $user->name, 'email' => $user->email, 'contact' => $user->mobile]),
        ];
    }

    // ---------------------------------------------------------------- 2. the app confirms

    /** Checkout finished: check the signature, ask Razorpay about the payment, then settle it. */
    public function verify(string $paymentId, string $orderId, string $signature): Company
    {
        $expected = hash_hmac('sha256', $orderId.'|'.$paymentId, (string) config('services.razorpay.key_secret'));
        if (! $this->enabled() || ! hash_equals($expected, $signature)) {
            throw ValidationException::withMessages(['payment' => __('पेमेंटची खात्री करता आली नाही. पैसे कापले असल्यास काही वेळात प्लॅन आपोआप सुरू होईल.')]);
        }

        // Scoped to the user's company: another company's order is simply "not found".
        $order = BillingOrder::where('razorpay_order_id', $orderId)->first();
        if (! $order) {
            throw ValidationException::withMessages(['payment' => __('पेमेंटची खात्री करता आली नाही. पैसे कापले असल्यास काही वेळात प्लॅन आपोआप सुरू होईल.')]);
        }

        $res = $this->rzp('get', '/payments/'.rawurlencode($paymentId));
        if ($res === null) {
            // Razorpay's API is down but the signature is genuine: don't lock a paying business out.
            // Flagged; the next check() confirms it (and captures it if needed).
            $r = $this->settle($order, ['id' => $paymentId, 'order_id' => $orderId, 'currency' => 'INR',
                'amount' => self::paise($order->amount), 'status' => 'captured'], 'verify', unverified: true);
        } elseif ($res->failed()) {
            Log::warning("Razorpay payment {$paymentId} lookup failed: ".$res->body());
            $r = ['result' => 'pending'];
        } else {
            $r = $this->settle($order, (array) $res->json(), 'verify');
        }

        if (in_array($r['result'], ['activated', 'repeat'], true) && $r['company']) {
            return $r['company'];
        }

        throw ValidationException::withMessages(['payment' => $r['result'] === 'needs_review'
            ? __('तुमचे पेमेंट मिळाले आहे, आम्ही ते तपासत आहोत. प्लॅन लवकरच सुरू होईल; गरज असल्यास सपोर्टशी संपर्क करा.')
            : __('पेमेंटची खात्री करता आली नाही. पैसे कापले असल्यास काही वेळात प्लॅन आपोआप सुरू होईल.')]);
    }

    // ---------------------------------------------------------------- 3. we ask Razorpay

    /**
     * Ask Razorpay about the current company's recent unpaid orders; activate the first one that was paid.
     *
     * @return array{result: string, company: ?Company, plan?: ?Plan} result: activated | needs_review | pending | none
     */
    public function checkCompany(bool $force = false, ?int $limit = null, int $timeout = 8): array
    {
        if (! $this->enabled()) {
            return ['result' => 'none', 'company' => null];
        }
        $orders = BillingOrder::where(function ($q) use ($force) {
            $q->where(function ($u) use ($force) {
                $u->whereIn('status', ['created', 'failed']);
                if (! $force) {
                    $u->whereNull('review_note');
                }
            })->orWhere(fn ($p) => $p->where('status', 'paid')->where('unverified', true));
        })
            ->where('created_at', '>=', now()->subDays($force ? 30 : 3))
            ->latest('id')->limit($limit ?? ($force ? 10 : 3))->get();

        $result = 'none';
        foreach ($orders as $order) {
            $r = $this->check($order, $force, $timeout);
            if ($r['result'] === 'activated') {
                return $r;
            }
            if ($r['result'] === 'needs_review') {
                $result = 'needs_review';
            } elseif ($r['result'] === 'pending' && $result === 'none') {
                $result = 'pending';
            }
        }

        return ['result' => $result, 'company' => null];
    }

    /** "Was this order paid?" via GET /orders/{id}/payments. */
    public function check(BillingOrder $order, bool $force = false, int $timeout = 8): array
    {
        $throttled = ! $force && $order->checked_at && $order->checked_at->gt(now()->subSeconds(self::CHECK_EVERY));

        if (in_array($order->status, ['paid', 'refunded'], true)) {
            if ($order->unverified && ! $throttled) {
                $order->forceFill(['checked_at' => now()])->save();
                $this->reconfirm($order, $timeout);
            }

            return [
                'result' => ! $order->unverified && $order->review_note && str_starts_with($order->review_note, 'plan given') ? 'needs_review' : 'repeat',
                'company' => Company::withTrashed()->find($order->company_id),
            ];
        }

        if ($throttled) {
            return ['result' => $order->review_note ? 'needs_review' : 'pending', 'company' => null];
        }
        $order->forceFill(['checked_at' => now()])->save();

        $res = $this->rzp('get', '/orders/'.rawurlencode($order->razorpay_order_id).'/payments', [], $timeout);
        if (! $res || $res->failed()) {
            return ['result' => $order->review_note ? 'needs_review' : 'pending', 'company' => null];
        }
        $items = collect($res->json('items') ?? []);
        $payment = $items->firstWhere('status', 'captured') ?? $items->firstWhere('status', 'authorized');

        return $payment
            ? $this->settle($order, $payment, $force ? 'admin_check' : 'check', timeout: $timeout)
            : ['result' => $order->review_note ? 'needs_review' : 'pending', 'company' => null];
    }

    /** An order activated on the signature alone: confirm it with Razorpay now (capture if needed) and clear the flag. */
    private function reconfirm(BillingOrder $order, int $timeout = 8): void
    {
        $res = $this->rzp('get', '/payments/'.rawurlencode((string) $order->razorpay_payment_id), [], $timeout);
        if (! $res || $res->failed()) {
            return; // still can't tell: keep the flag
        }
        $status = $res->json('status');
        if ($status === 'authorized' && (int) $res->json('amount') === self::paise($order->amount)) {
            $status = $this->capture($order, (string) $order->razorpay_payment_id, $timeout)['status'] ?? null;
        }
        $ok = $status === 'captured' && $res->json('order_id') === $order->razorpay_order_id
            && (int) $res->json('amount') === self::paise($order->amount);

        $existingNote = (string) $order->review_note;
        $wasOnlyUnverified = str_starts_with($existingNote, self::UNVERIFIED);

        if ($ok) {
            $order->forceFill([
                'unverified' => false,
                'review_note' => $wasOnlyUnverified ? null : $order->review_note,
            ])->save();

            return;
        }

        $msg = "plan given but Razorpay says payment is {$status}: check / end plan";
        $note = (! $wasOnlyUnverified && $existingNote !== '') ? "{$msg}; {$existingNote}" : $msg;
        $order->forceFill([
            'unverified' => false,
            'review_note' => mb_substr($note, 0, 255),
        ])->save();
    }

    // ---------------------------------------------------------------- 4. Razorpay tells us

    /**
     * Razorpay webhook (no login): signature over the RAW body with the webhook secret.
     * Returns HTTP status: 400 for bad signature, 409 when an earlier delivery is still processing,
     * 200 when handled or already handled. Throws (→ 500, Razorpay retries) only when our own processing crashed.
     */
    public function webhook(string $rawBody, ?string $signature, ?string $eventId = null): int
    {
        $secret = (string) config('services.razorpay.webhook_secret');
        if (! $secret) {
            Log::error('Razorpay webhook received but RAZORPAY_WEBHOOK_SECRET is not set.');

            return 400;
        }
        if (! $signature || ! hash_equals(hash_hmac('sha256', $rawBody, $secret), $signature)) {
            return 400;
        }

        $event = json_decode($rawBody, true) ?: [];
        $name = (string) ($event['event'] ?? '');
        $payment = $event['payload']['payment']['entity'] ?? [];
        $refund = $event['payload']['refund']['entity'] ?? [];
        $orderId = $event['payload']['order']['entity']['id'] ?? $payment['order_id'] ?? null;
        $paymentId = $payment['id'] ?? $refund['payment_id'] ?? null;

        $row = $this->claimEvent($eventId, $name, $orderId, $paymentId);
        if (! $row instanceof BillingEvent) {
            return $row === 'busy' ? 409 : 200;
        }

        try {
            [$result, $note, $companyId] = $this->handleEvent($name, $payment, $refund, $orderId);
            $row->update(['result' => $result, 'note' => $note ? mb_substr($note, 0, 255) : null, 'company_id' => $companyId]);
        } catch (Throwable $e) {
            // Forget the event so Razorpay's retry (same event id) is processed, not skipped as a duplicate.
            $row->delete();
            throw $e;
        }

        return 200;
    }

    /** Store the event id once. Returns BillingEvent if claimed, 'busy' if still processing, 'duplicate' if already handled. */
    private function claimEvent(?string $eventId, string $name, ?string $orderId, ?string $paymentId): BillingEvent|string
    {
        $fields = ['event' => mb_substr($name ?: 'unknown', 0, 40), 'razorpay_order_id' => $orderId,
            'razorpay_payment_id' => $paymentId, 'result' => 'processing'];
        if (! $eventId) {
            return BillingEvent::create($fields);
        }

        $existing = BillingEvent::where('event_id', $eventId)->first();
        if (! $existing) {
            try {
                return BillingEvent::create($fields + ['event_id' => $eventId]);
            } catch (UniqueConstraintViolationException) {
                $existing = BillingEvent::where('event_id', $eventId)->first();

                return $existing && $existing->result !== 'processing' ? 'duplicate' : 'busy';
            }
        }
        // A first try that died half-way (killed process) leaves "processing" behind: take it over.
        if ($existing->result === 'processing') {
            if ($existing->updated_at->lt(now()->subMinute())) {
                $taken = BillingEvent::whereKey($existing->id)
                    ->where('result', 'processing')
                    ->where('updated_at', '<', now()->subMinute())
                    ->update(['updated_at' => now()]);
                if ($taken > 0) {
                    return $existing->refresh();
                }
                $existing->refresh();

                return $existing->result === 'processing' ? 'busy' : 'duplicate';
            }

            return 'busy';
        }

        return 'duplicate';
    }

    /** @return array{0: string, 1: ?string, 2: ?int} result, note, company id */
    private function handleEvent(string $name, array $payment, array $refund, ?string $orderId): array
    {
        if (in_array($name, ['payment.authorized', 'payment.captured', 'order.paid'], true)) {
            $order = $orderId ? BillingOrder::withoutGlobalScope('company')->where('razorpay_order_id', $orderId)->first() : null;
            if (! $order) {
                Log::info("Razorpay {$name}: unknown order ".($orderId ?? '-'));

                return ['ignored', 'unknown order', null];
            }
            if (empty($payment['id'])) {
                return ['ignored', 'no payment in event', $order->company_id];
            }
            $r = CurrentCompany::run($order->company_id, fn () => $this->settle($order, $payment, 'webhook', timeout: 4));

            return [$r['result'], $r['note'] ?? null, $order->company_id];
        }

        if ($name === 'payment.failed') {
            $order = $orderId ? BillingOrder::withoutGlobalScope('company')->where('razorpay_order_id', $orderId)->first() : null;
            // Events arrive out of order: never touch an order that is already paid.
            if ($order && $order->status === 'created') {
                $order->update(['status' => 'failed']);
            }

            return ['failed', $payment['error_description'] ?? null, $order?->company_id];
        }

        if ($name === 'refund.processed') {
            return $this->recordRefund($payment, $refund);
        }

        return ['ignored', null, null];
    }

    /** A refund made in the Razorpay dashboard. The plan is NOT shortened automatically (owner decides). */
    private function recordRefund(array $payment, array $refund): array
    {
        $paymentId = $payment['id'] ?? $refund['payment_id'] ?? null;
        $row = $paymentId ? BillingPayment::withoutGlobalScope('company')->where('razorpay_payment_id', $paymentId)->first() : null;
        if (! $row) {
            return $this->recordUnlinkedRefund($payment, $refund, $paymentId);
        }

        // The payment entity carries the cumulative refunded amount; fall back to this refund's amount.
        $refunded = isset($payment['amount_refunded'])
            ? ((int) $payment['amount_refunded']) / 100
            : max($row->refunded_amount, ((int) ($refund['amount'] ?? 0)) / 100);
        $refunded = min($refunded, $row->amount);
        $full = $refunded >= $row->amount;

        $row->update(['refunded_amount' => $refunded, 'status' => $full ? 'refunded' : 'paid']);
        if ($full && $row->billing_order_id) {
            BillingOrder::withoutGlobalScope('company')->whereKey($row->billing_order_id)->update(['status' => 'refunded']);
        }
        Log::info("Razorpay refund on {$paymentId}: ₹{$refunded} refunded".($full ? ' (full)' : ''));

        return ['refunded', $full ? 'full refund' : 'partial refund ₹'.$refunded, $row->company_id];
    }

    /** Refund for a payment that wasn't activated (e.g. second payment on a paid order, or wrong amount): update the order's note. */
    private function recordUnlinkedRefund(array $payment, array $refund, ?string $paymentId): array
    {
        $orderId = $payment['order_id'] ?? null;
        $order = $orderId
            ? BillingOrder::withoutGlobalScope('company')->where('razorpay_order_id', $orderId)->first()
            : null;
        if (! $order && $paymentId) {
            $order = BillingOrder::withoutGlobalScope('company')
                ->where(fn ($q) => $q->where('razorpay_payment_id', $paymentId)->orWhere('review_note', 'like', "%{$paymentId}%"))
                ->latest('id')->first();
        }
        if (! $order) {
            Log::warning('Razorpay refund for unknown payment '.($paymentId ?? '-'));

            return ['ignored', 'refund for unknown payment', null];
        }

        $rupees = ((int) ($payment['amount_refunded'] ?? $refund['amount'] ?? 0)) / 100;
        if ($order->review_note && ! str_contains($order->review_note, 'refunded')) {
            $suffix = $rupees > 0 ? " — refunded ₹{$rupees}" : ' — refunded';
            $base = mb_substr($order->review_note, 0, 255 - mb_strlen($suffix));
            $order->forceFill(['review_note' => $base.$suffix])->save();
        }
        Log::info('Razorpay refund for flagged payment '.($paymentId ?? '-')." on order {$order->razorpay_order_id}");

        return ['refunded', $rupees > 0 ? "flagged payment refunded ₹{$rupees}" : 'flagged payment refunded', $order->company_id];
    }

    // ---------------------------------------------------------------- the one gate

    /**
     * Turn one Razorpay payment for our order into plan time — or explain why not.
     *
     * @return array{result: string, company: ?Company, plan?: ?Plan, note?: string} activated | repeat | needs_review | pending | failed
     */
    private function settle(BillingOrder $order, array $payment, string $source, bool $unverified = false, int $timeout = 8): array
    {
        $paymentId = (string) ($payment['id'] ?? '');

        if (in_array($order->status, ['paid', 'refunded'], true)) {
            if (! $order->razorpay_payment_id || $order->razorpay_payment_id === $paymentId) {
                return ['result' => 'repeat', 'company' => Company::withTrashed()->find($order->company_id)];
            }

            // A second captured payment on an order that is already paid (late authorization): real money, refund it.
            return $this->review($order, "second payment {$paymentId} on paid order: refund it", $source);
        }

        $company = Company::withTrashed()->find($order->company_id);
        if (! $company || $company->trashed()) {
            return $this->review($order, "company deleted; payment {$paymentId}", $source);
        }
        if ($paymentId === '' || ($payment['order_id'] ?? null) !== $order->razorpay_order_id) {
            return $this->review($order, "payment {$paymentId} is for order ".($payment['order_id'] ?? '-'), $source);
        }
        if (($payment['currency'] ?? null) !== 'INR') {
            return $this->review($order, "payment {$paymentId} currency ".($payment['currency'] ?? '-'), $source);
        }
        if ((int) ($payment['amount'] ?? -1) !== self::paise($order->amount)) {
            return $this->review($order, "payment {$paymentId} amount ".($payment['amount'] ?? '-').' paise, expected '.self::paise($order->amount), $source);
        }

        $status = $payment['status'] ?? null;
        if ($status === null) { // no state in what we were given: ask Razorpay
            $res = $this->rzp('get', '/payments/'.rawurlencode($paymentId), [], $timeout);
            $status = $res && $res->successful() && $res->json('order_id') === $order->razorpay_order_id ? $res->json('status') : null;
        }
        if ($status === 'authorized') {
            // Not captured = Razorpay refunds it in a few days. Capture it ourselves, with OUR amount.
            $status = $this->capture($order, $paymentId, $timeout)['status'] ?? null;
        }
        if ($status !== 'captured') {
            Log::info("Razorpay payment {$paymentId} ({$source}) not captured: ".($status ?? 'unknown'));

            return ['result' => $status === 'failed' ? 'failed' : 'pending', 'company' => null];
        }

        return $this->activate($order, $paymentId, $source, $unverified);
    }

    /** POST /payments/{id}/capture; if that fails (e.g. already captured), look the payment up again. */
    private function capture(BillingOrder $order, string $paymentId, int $timeout = 8): array
    {
        $res = $this->rzp('post', '/payments/'.rawurlencode($paymentId).'/capture', [
            'amount' => self::paise($order->amount), 'currency' => 'INR',
        ], $timeout);
        if ($res && $res->successful()) {
            return (array) $res->json();
        }
        Log::info("Razorpay capture {$paymentId}: ".($res?->body() ?? 'unreachable'));
        $again = $this->rzp('get', '/payments/'.rawurlencode($paymentId), [], $timeout);

        return $again && $again->successful() ? (array) $again->json() : [];
    }

    /** Store the payment once and extend the company's plan by the order's period. */
    private function activate(BillingOrder $order, string $paymentId, string $source, bool $unverified): array
    {
        return DB::transaction(function () use ($order, $paymentId, $source, $unverified) {
            // Lock order: company first, then the order — two activations queue up here.
            $company = Company::whereKey($order->company_id)->lockForUpdate()->firstOrFail();
            $order = BillingOrder::withoutGlobalScope('company')->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (in_array($order->status, ['paid', 'refunded'], true)) {
                if ($order->razorpay_payment_id && $order->razorpay_payment_id !== $paymentId) {
                    return $this->review($order, "second payment {$paymentId} on paid order: refund it", $source);
                }
                $order->update(['status' => $order->status === 'refunded' ? 'refunded' : 'paid',
                    'razorpay_payment_id' => $order->razorpay_payment_id ?? $paymentId]);

                return ['result' => 'repeat', 'company' => $company];
            }
            if (BillingPayment::withoutGlobalScope('company')->where('razorpay_payment_id', $paymentId)->exists()) {
                return ['result' => 'repeat', 'company' => $company];
            }

            $plan = $order->plan;
            $interval = $order->interval ?: $plan->interval;
            $from = $company->expires_at && $company->expires_at->isFuture() ? $company->expires_at->copy() : now()->startOfDay();
            // NoOverflow: 31 Jan + 1 month = 28/29 Feb, not 2/3 Mar.
            $end = $interval === 'year' ? $from->addYearNoOverflow() : $from->addMonthNoOverflow();

            $company->update(['expires_at' => $end, 'plan_id' => $plan->id, 'plan' => $plan->name]);
            $order->update([
                'status' => 'paid',
                'razorpay_payment_id' => $paymentId,
                'unverified' => $unverified,
                'review_note' => $unverified ? self::UNVERIFIED.' (Razorpay API unreachable): verify in dashboard' : null,
                'checked_at' => $unverified ? now() : $order->checked_at,
            ]);
            BillingPayment::create([
                'company_id' => $company->id,
                'billing_order_id' => $order->id,
                'plan_id' => $plan->id,
                'razorpay_payment_id' => $paymentId,
                'amount' => $order->amount,
                'period_end' => $end,
            ]);
            Log::info("Razorpay payment {$paymentId} activated company {$company->id} until {$end->toDateString()} via {$source}");

            return ['result' => 'activated', 'company' => $company, 'plan' => $plan];
        });
    }

    private function planLabel(Plan $plan): string
    {
        return app()->getLocale() === 'en' ? $plan->name : ($plan->name_mr ?: $plan->name);
    }

    private function review(BillingOrder $order, string $note, string $source): array
    {
        $order->forceFill(['review_note' => mb_substr($note, 0, 255)])->save();
        Log::warning("Razorpay order {$order->razorpay_order_id} needs review ({$source}): {$note}");

        return ['result' => 'needs_review', 'company' => null, 'note' => $note];
    }

    public function paidMessage(Company $company): string
    {
        return __('पेमेंट यशस्वी! तुमचा प्लॅन :date पर्यंत सुरू आहे.', ['date' => $company->expires_at->format('d/m/Y')]);
    }
}
