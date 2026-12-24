<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingPayment;
use App\Models\AdminAuditLog;
use App\Models\PaymentPlace;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The super admin's list of places plan money goes to (offline payments pick one). Places are switched off, not deleted. */
class PaymentPlaceController extends Controller
{
    public function index()
    {
        $totals = BillingPayment::withoutGlobalScope('company')->whereNotNull('place_id')
            ->selectRaw('place_id, COUNT(*) AS n, SUM(amount) AS total')->groupBy('place_id')->get()->keyBy('place_id');

        return response()->json(['data' => PaymentPlace::orderByDesc('is_active')->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (PaymentPlace $p) => $this->present($p) + [
                'payments' => (int) ($totals[$p->id]->n ?? 0),
                'total' => round((float) ($totals[$p->id]->total ?? 0), 2),
            ])->all()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules(), $this->messages());
        $place = PaymentPlace::create(['name' => $data['name'], 'sort_order' => (int) PaymentPlace::max('sort_order') + 1]);

        return response()->json(['message' => __('ठिकाण जोडले.'), 'data' => $this->present($place)], 201);
    }

    public function update(Request $request, PaymentPlace $place)
    {
        $data = $request->validate($this->rules($place) + ['is_active' => ['sometimes', 'boolean']], $this->messages());
        $place->update($data);

        return response()->json(['message' => __('ठिकाण जतन झाले.'), 'data' => $this->present($place)]);
    }

    /** Offline payments that have no place yet (older ones), newest first, with their company. */
    public function unplaced()
    {
        $rows = BillingPayment::withoutGlobalScope('company')->with(['company:id,name,name_mr', 'plan:id,name'])
            ->where('mode', 'offline')->whereNull('place_id')->latest('id')->limit(300)->get();

        return response()->json(['data' => $rows->map(fn (BillingPayment $p) => [
            'id' => $p->id,
            'date' => $p->created_at?->toDateString(),
            'amount' => $p->amount,
            'method' => $p->method,
            'note' => $p->note,
            'plan' => $p->plan?->name,
            'company' => $p->company ? ['id' => $p->company->id, 'name' => $p->company->name_mr ?: $p->company->name] : null,
        ])->all()]);
    }

    /** Say where an offline payment's money went (for older payments recorded before places existed). */
    public function assign(Request $request, int $payment)
    {
        $data = $request->validate(['place_id' => ['required', 'integer', Rule::exists('payment_places', 'id')->where('is_active', true)]], [
            'place_id.required' => __('कृपया पेमेंट कुठे मिळाले ते निवडा.'),
            'place_id.exists' => __('कृपया पेमेंट कुठे मिळाले ते निवडा.'),
        ]);
        $p = BillingPayment::withoutGlobalScope('company')->findOrFail($payment);
        if ($p->mode !== 'offline') {
            throw ValidationException::withMessages(['payment' => __('फक्त ऑफलाइन पेमेंटला ठिकाण देता येते.')]);
        }
        $p->update(['place_id' => $data['place_id']]);
        AdminAuditLog::create([
            'user_id' => $request->user()->id, 'company_id' => $p->company_id, 'action' => 'company.payment_place_set',
            'meta' => ['amount' => (float) $p->amount, 'place' => PaymentPlace::whereKey($data['place_id'])->value('name')],
        ]);

        return response()->json(['message' => __('ठिकाण जतन झाले.')]);
    }

    private function rules(?PaymentPlace $place = null): array
    {
        return ['name' => [$place ? 'sometimes' : 'required', 'string', 'max:60', Rule::unique('payment_places', 'name')->ignore($place?->id)]];
    }

    private function messages(): array
    {
        return [
            'name.required' => __('कृपया ठिकाणाचे नाव टाका.'),
            'name.unique' => __('हे ठिकाण आधीच आहे.'),
        ];
    }

    private function present(PaymentPlace $p): array
    {
        return $p->only('id', 'name', 'is_active');
    }
}
