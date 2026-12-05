<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StaffRequest;
use App\Models\Customer;
use App\Models\User;
use App\Services\DeliverySummaryService;
use App\Support\CurrentCompany;
use Illuminate\Http\Request;

/**
 * The owner's "Delivery boys" screen: add a delivery boy, switch him on / off, reset his password,
 * and see his day. Only the owner, and only where the super admin switched delivery logins on.
 * (A delivery boy is a user of the company with role "delivery"; see EnsureRoleAccess for what he may open.)
 */
class StaffController extends Controller
{
    public function __construct(private DeliverySummaryService $summary) {}

    public function index(Request $request)
    {
        $this->allowed($request);
        $today = now()->toDateString();

        return response()->json(['data' => $this->boys()->map(fn (User $u) => $this->present($u) + ['today' => $this->summary->forUser($u->id, $today)])->all()]);
    }

    public function store(StaffRequest $request)
    {
        $this->allowed($request);
        $d = $request->validated();
        $companyId = CurrentCompany::require();

        $user = User::create([
            'company_id' => $companyId,
            'role' => User::DELIVERY,
            'is_active' => true,
            'name' => $d['name'],
            'mobile' => $d['mobile'],
            // The login is the mobile number; the email column is required and unique, so a placeholder is made unless one is given.
            'email' => $d['email'] ?? "delivery{$d['mobile']}.{$companyId}@easyjar.local",
            'password' => $d['password'],
        ]);

        return response()->json(['message' => __('डिलिव्हरी बॉय जोडला.'), 'data' => $this->present($user)], 201);
    }

    public function update(StaffRequest $request, string $staff)
    {
        $this->allowed($request);
        $user = $this->find($staff);
        $d = $request->validated();

        $user->fill(array_intersect_key($d, array_flip(['name', 'mobile', 'email', 'is_active', 'password'])))->save();
        // A new password, or switching him off, ends his login on every phone right away.
        if (! empty($d['password']) || (array_key_exists('is_active', $d) && ! filter_var($d['is_active'], FILTER_VALIDATE_BOOLEAN))) {
            $user->tokens()->delete();
        }

        return response()->json(['message' => __('डिलिव्हरी बॉयची माहिती जतन झाली.'), 'data' => $this->present($user->refresh())]);
    }

    /** One delivery boy's day. ?date=YYYY-MM-DD (default today). */
    public function summary(Request $request, string $staff)
    {
        $this->allowed($request);
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $user = $this->find($staff);

        return response()->json(['staff' => $this->present($user), 'summary' => $this->summary->forUser($user->id, $request->input('date', now()->toDateString()))]);
    }

    /** The logged-in user's own day (what the delivery boy hands over). */
    public function mine(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        return response()->json($this->summary->forUser((int) $request->user()->id, $request->input('date', now()->toDateString())));
    }

    private function allowed(Request $request): void
    {
        abort_unless($request->user()->role === User::OWNER, 403);
        abort_unless((bool) CurrentCompany::get()?->delivery_enabled, 404);
    }

    private function boys()
    {
        return User::where('company_id', CurrentCompany::require())->where('role', User::DELIVERY)->orderBy('name')->get();
    }

    private function find(string $id): User
    {
        return User::where('company_id', CurrentCompany::require())->where('role', User::DELIVERY)->findOrFail($id);
    }

    private function present(User $u): array
    {
        return $u->only('id', 'name', 'mobile', 'is_active') + [
            'customers' => Customer::where('delivery_user_id', $u->id)->count(),
        ];
    }
}
