<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingPayment;
use App\Models\PaymentPlace;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
