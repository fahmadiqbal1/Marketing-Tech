<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SystemEvent;
use App\Services\Billing\PlanGate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AdminController extends Controller
{
    public function __construct(private readonly PlanGate $gate) {}

    /** Tenant directory with subscription + status at a glance. */
    public function index(Request $request)
    {
        $search = trim((string) $request->query('q', ''));

        $businesses = Business::query()
            ->with(['subscription.plan'])
            ->withCount('users')
            ->when($search !== '', fn ($q) => $q->where('name', 'ilike', "%{$search}%")->orWhere('slug', 'ilike', "%{$search}%"))
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        return view('admin.tenants', [
            'businesses' => $businesses,
            'search'     => $search,
            'stats'      => [
                'total'      => Business::count(),
                'active'     => Business::where('is_active', true)->count(),
                'suspended'  => Business::where('is_active', false)->count(),
                'subscribed' => Subscription::whereIn('status', ['active', 'trialing'])->distinct('business_id')->count('business_id'),
            ],
        ]);
    }

    /** Single-tenant detail: usage, plan, users, lifecycle actions. */
    public function show(Business $business)
    {
        $business->load(['subscription.plan', 'users']);

        return view('admin.tenant', [
            'business' => $business,
            'snapshot' => $this->gate->snapshot($business),
            'plans'    => Plan::active()->get(),
        ]);
    }

    public function suspend(Request $request, Business $business)
    {
        $business->forceFill(['is_active' => false])->save();
        $this->audit('admin.tenant.suspended', "Suspended tenant {$business->name}", $business);

        return back()->with('status', "{$business->name} has been suspended.");
    }

    public function restore(Request $request, Business $business)
    {
        $business->forceFill(['is_active' => true])->save();
        $this->audit('admin.tenant.restored', "Restored tenant {$business->name}", $business);

        return back()->with('status', "{$business->name} has been reactivated.");
    }

    /** Grant a complimentary (non-Stripe) plan — useful for grandfathering. */
    public function grantPlan(Request $request, Business $business)
    {
        $validated = $request->validate(['plan' => 'required|string|exists:plans,slug']);
        $plan = Plan::where('slug', $validated['plan'])->firstOrFail();

        Subscription::updateOrCreate(
            ['business_id' => $business->id, 'stripe_subscription_id' => null],
            [
                'plan_id'            => $plan->id,
                'status'             => 'active',
                'current_period_end' => now()->addYear(),
                'cancel_at_period_end' => false,
                'canceled_at'        => null,
                'ends_at'            => null,
            ]
        );

        $this->audit('admin.tenant.plan_granted', "Granted {$plan->name} to {$business->name}", $business, ['plan' => $plan->slug]);

        return back()->with('status', "Granted the {$plan->name} plan to {$business->name}.");
    }

    public function extendTrial(Request $request, Business $business)
    {
        $days = (int) $request->input('days', 30);
        $business->forceFill(['trial_ends_at' => now()->addDays(max(1, $days))])->save();
        $this->audit('admin.tenant.trial_extended', "Extended {$business->name} trial by {$days}d", $business, ['days' => $days]);

        return back()->with('status', "Extended {$business->name}'s trial by {$days} days.");
    }

    /** Log in as a tenant's admin user for support; original operator is remembered. */
    public function impersonate(Request $request, Business $business)
    {
        $target = $business->users()->orderBy('created_at')->first();
        if (! $target) {
            return back()->with('error', 'That tenant has no users to impersonate.');
        }

        $request->session()->put('impersonator_id', Auth::id());
        Auth::login($target);
        $this->audit('admin.impersonate.start', "Impersonating {$target->email}", $business, ['target_user' => $target->id]);

        return redirect('/dashboard');
    }

    /** Return to the operator account after impersonating. */
    public function stopImpersonate(Request $request)
    {
        $originalId = $request->session()->pull('impersonator_id');
        if ($originalId && ($admin = \App\Models\User::find($originalId))) {
            Auth::login($admin);
            $this->audit('admin.impersonate.stop', 'Stopped impersonating', null);

            return redirect('/admin');
        }

        return redirect('/dashboard');
    }

    private function audit(string $type, string $message, ?Business $business, array $payload = []): void
    {
        SystemEvent::emit(
            $type,
            $message,
            'info',
            'admin',
            $business?->id,
            $business ? Business::class : null,
            array_merge($payload, ['operator' => Auth::id()]),
        );
    }
}
