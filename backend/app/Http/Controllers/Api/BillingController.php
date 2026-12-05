<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BillingOrder;
use App\Models\BillingPayment;
use App\Models\Plan;
use App\Services\BillingService;
use App\Support\CurrentCompany;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Plan & payment screen of a company. Reachable even after the plan has expired
 * (EnsureCompanyAccess lets billing.* routes through), so the company can pay to continue.
 */
class BillingController extends Controller
{
    public function __construct(private BillingService $billing) {}

    public function index()
    {
        $company = CurrentCompany::get();

        return response()->json([
            'enabled' => $this->billing->enabled(),
            'company' => [
                'plan' => $company->plan,
                'plan_id' => $company->plan_id,
                'expires_at' => $company->expires_at?->toDateString(),
                'expired' => $company->isExpired(),
                'awaiting_payment' => $company->awaitingFirstPayment(),
            ],
            // A payment of ours that support has to look at (wrong amount, second payment...).
            'payment_review' => BillingOrder::whereNotNull('review_note')->where('status', '!=', 'paid')
                ->where('created_at', '>=', now()->subDays(30))->exists(),
            'plans' => Plan::where('is_active', true)->orderBy('sort_order')->orderBy('price')->get()
                ->map(fn (Plan $p) => $p->only('id', 'name', 'name_mr', 'price', 'interval', 'description', 'description_mr')),
            'payments' => BillingPayment::with('plan:id,name,name_mr')->latest('id')->limit(24)->get()
                ->map(fn (BillingPayment $p) => [
                    'id' => $p->id,
                    'date' => $p->created_at->toDateString(),
                    'plan' => $p->plan?->name,
                    'amount' => $p->amount,
                    'refunded_amount' => $p->refunded_amount,
                    'status' => $p->status,
                    'period_end' => $p->period_end?->toDateString(),
                ]),
        ]);
    }

    public function order(Request $request)
    {
        $data = $request->validate(['plan_id' => ['required', 'integer', Rule::exists('plans', 'id')->where('is_active', true)->whereNull('deleted_at')]]);

        return response()->json($this->billing->order(Plan::findOrFail($data['plan_id']), $request->user()));
    }

    public function verify(Request $request)
    {
        $data = $request->validate([
            'razorpay_payment_id' => ['required', 'string', 'max:40'],
            'razorpay_order_id' => ['required', 'string', 'max:40'],
            'razorpay_signature' => ['required', 'string', 'max:200'],
        ]);
        $company = $this->billing->verify($data['razorpay_payment_id'], $data['razorpay_order_id'], $data['razorpay_signature']);

        return response()->json([
            'result' => 'activated',
            'message' => $this->billing->paidMessage($company),
            'expires_at' => $company->expires_at->toDateString(),
        ]);
    }

    /**
     * "Did my payment go through?" — asks Razorpay about this company's recent unpaid orders.
     * Called silently when the plans screen opens / comes back into view, and after a failed confirm.
     * result: activated | needs_review | pending | none
     */
    public function check()
    {
        $r = $this->billing->checkCompany();
        $company = $r['company'];

        return response()->json([
            'result' => $r['result'],
            'message' => $company ? $this->billing->paidMessage($company) : null,
            'expires_at' => $company?->expires_at?->toDateString(),
        ]);
    }

    /** Razorpay → us (no login). 400 = bad signature, 409 = still processing (retry later), 200 = done. */
    public function webhook(Request $request)
    {
        $status = $this->billing->webhook($request->getContent(), $request->header('X-Razorpay-Signature'), $request->header('X-Razorpay-Event-Id'));

        return response()->json(['ok' => $status === 200], $status);
    }
}
