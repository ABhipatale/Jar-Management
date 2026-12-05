<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SettingsRequest;
use App\Models\Jar;
use App\Services\BrandingService;
use App\Services\IconService;
use App\Services\JarService;
use App\Services\PaymentQrService;
use App\Services\SettingService;
use App\Services\StampService;
use App\Support\CurrentCompany;
use App\Support\Products;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SettingController extends Controller
{
    /** Settings fields that are stored on the company row (name, install label). */
    private const COMPANY_FIELDS = [
        'business_name' => 'name',
        'business_name_mr' => 'name_mr',
        'short_name' => 'short_name',
    ];

    public function __construct(
        private SettingService $settings,
        private JarService $jars,
        private BrandingService $branding,
        private IconService $icons,
        private PaymentQrService $payQr,
        private StampService $stamp,
    ) {}

    public function show()
    {
        return response()->json($this->payload());
    }

    public function update(SettingsRequest $request)
    {
        $data = $request->validated();

        DB::transaction(function () use ($data) {
            $company = [];
            foreach (self::COMPANY_FIELDS as $field => $column) {
                if (array_key_exists($field, $data)) {
                    $company[$column] = $data[$field] ?: null;
                    unset($data[$field]);
                }
            }
            if ($company) {
                // The name is required; an empty Marathi name / label falls back to it.
                if (array_key_exists('name', $company) && ! $company['name']) {
                    unset($company['name']);
                }
                CurrentCompany::get()->update($company);
            }
            if (array_key_exists('total_jars', $data)) {
                $this->jars->setTotal((int) $data['total_jars']);
                unset($data['total_jars']);
            }
            if (array_key_exists('total_bottles', $data)) {
                if (CurrentCompany::get()->bottles_enabled) {
                    $this->jars->setTotal((int) $data['total_bottles'], Products::BOTTLE);
                }
                unset($data['total_bottles']);
            }
            if (array_key_exists('bottle_priority', $data)) {
                $data['bottle_priority'] = $data['bottle_priority'] ? '1' : '0';
            }
            if (array_key_exists('jar_tracking', $data)) {
                $data['jar_tracking'] = $data['jar_tracking'] ? '1' : '0';
            }
            $this->settings->save($data);
        });

        return response()->json($this->payload() + ['message' => __('सेटिंग्ज जतन झाल्या.')]);
    }

    public function uploadLogo(Request $request)
    {
        $request->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096']], [
            'logo.required' => __('कृपया लोगो निवडा.'),
            'logo.image' => __('हा फोटो वाचता आला नाही. कृपया PNG किंवा JPG निवडा.'),
            'logo.mimes' => __('हा फोटो वाचता आला नाही. कृपया PNG किंवा JPG निवडा.'),
            'logo.max' => __('लोगो 4 MB पेक्षा लहान असावा.'),
        ]);
        $this->icons->store(CurrentCompany::get(), $request->file('logo'));

        return response()->json($this->payload() + ['message' => __('लोगो जतन झाला.')]);
    }

    public function removeLogo()
    {
        $this->icons->remove(CurrentCompany::get());

        return response()->json($this->payload() + ['message' => __('लोगो काढला.')]);
    }

    /** The shop's UPI QR photo, linked from udhari WhatsApp messages. */
    public function uploadPayQr(Request $request)
    {
        $request->validate(['qr' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120']], [
            'qr.required' => __('कृपया QR चा फोटो निवडा.'),
            'qr.image' => __('हा फोटो वाचता आला नाही. कृपया PNG किंवा JPG निवडा.'),
            'qr.mimes' => __('हा फोटो वाचता आला नाही. कृपया PNG किंवा JPG निवडा.'),
            'qr.max' => __('QR फोटो 5 MB पेक्षा लहान असावा.'),
        ]);
        $this->payQr->store(CurrentCompany::get(), $request->file('qr'));

        return response()->json($this->payload() + ['message' => __('QR जतन झाला.')]);
    }

    public function removePayQr()
    {
        $this->payQr->remove(CurrentCompany::get());

        return response()->json($this->payload() + ['message' => __('QR काढला.')]);
    }

    /** The shop's seal / signature, printed on customer bills. */
    public function stamp()
    {
        return response()->json(['stamp' => $this->stamp->dataUrl(CurrentCompany::get())]);
    }

    public function uploadStamp(Request $request)
    {
        $request->validate(['stamp' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:4096']], [
            'stamp.required' => __('कृपया शिक्क्याचा फोटो निवडा.'),
            'stamp.image' => __('हा फोटो वाचता आला नाही. कृपया PNG किंवा JPG निवडा.'),
            'stamp.mimes' => __('हा फोटो वाचता आला नाही. कृपया PNG किंवा JPG निवडा.'),
            'stamp.max' => __('शिक्क्याचा फोटो 4 MB पेक्षा लहान असावा.'),
        ]);
        $this->stamp->store(CurrentCompany::get(), $request->file('stamp'));

        return response()->json($this->payload() + ['message' => __('सही शिक्का जतन झाला.')]);
    }

    public function removeStamp()
    {
        $this->stamp->remove(CurrentCompany::get());

        return response()->json($this->payload() + ['message' => __('सही शिक्का काढला.')]);
    }

    private function payload(): array
    {
        $company = CurrentCompany::get()->refresh();
        $settings = $this->settings->all();
        $qr = $this->payQr->find($company);

        return $settings + [
            'pay_qr_url' => $this->payQr->imageUrl($company, $qr),
            // Link added to udhari WhatsApp messages (null = nothing set up yet).
            'pay_url' => $this->payQr->payUrl($company, (bool) $qr, (string) $settings['upi_id']),
            'has_stamp' => $this->stamp->find($company) !== null,
            'business_name' => $company->name,
            'business_name_mr' => $company->name_mr ?? '',
            'short_name' => $company->short_name ?? '',
            'total_jars' => Jar::where('product', Products::JAR)->count(),
            'total_bottles' => Jar::where('product', Products::BOTTLE)->count(),
            // Switched on per company by the super admin; the app hides what is off.
            'features' => [
                'bottles' => (bool) $company->bottles_enabled,
                'deposit' => (bool) $company->deposit_enabled,
                'routes' => (bool) $company->routes_enabled,
                'temporary' => (bool) $company->temporary_enabled,
                'delivery' => (bool) $company->delivery_enabled,
            ],
            'branding' => $this->branding->forCompany($company),
        ];
    }
}
