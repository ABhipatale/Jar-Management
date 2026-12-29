<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\Company;
use App\Services\CustomerImportService;
use Illuminate\Http\Request;

/** Super admin: import a company's customers from its old software (the browser reads the Excel / CSV file). */
class CustomerImportController extends Controller
{
    public function __construct(private CustomerImportService $import) {}

    public function preview(Request $request, Company $company)
    {
        return response()->json($this->import->preview($company, $this->rows($request)));
    }

    public function store(Request $request, Company $company)
    {
        $plan = $this->import->import($company, $this->rows($request), $request->boolean('add_stock'));
        AdminAuditLog::create([
            'user_id' => $request->user()->id, 'company_id' => $company->id, 'action' => 'company.customers_imported',
            'meta' => $plan['summary'],
        ]);

        return response()->json(['message' => __(':n ग्राहक इम्पोर्ट झाले.', ['n' => $plan['summary']['ready']])] + $plan, 201);
    }

    private function rows(Request $request): array
    {
        return $request->validate(
            ['rows' => ['required', 'array', 'min:1', 'max:'.CustomerImportService::MAX_ROWS]],
            ['rows.max' => __('एका वेळी जास्तीत जास्त :n ग्राहक इम्पोर्ट करता येतात.', ['n' => CustomerImportService::MAX_ROWS])],
        )['rows'];
    }
}
