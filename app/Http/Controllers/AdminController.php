<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SystemEvent;
use App\Models\User;
use App\Services\Billing\PlanGate;
use App\Services\TenantPurgeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    public function __construct(private readonly PlanGate $gate) {}

    /**
     * Operator onboards a new client business (the agency flow — no self-serve
     * signup required). Optionally creates an owner login and assigns a plan.
     */
    public function createTenant(Request $request)
    {
        $validated = $request->validate([
            'business_name' => 'required|string|max:255',
            'owner_email'   => 'nullable|email:rfc,strict|unique:users,email',
            'owner_name'    => 'nullable|string|max:255',
            'owner_password'=> 'nullable|string|min:8',
            'plan'          => 'nullable|string|exists:plans,slug',
            'trial_days'    => 'nullable|integer|min:0|max:365',
            // Onboarding interview — everything optional, everything useful.
            'website_url'   => 'nullable|url|max:255',
            'linkedin_url'  => 'nullable|url|max:255',
            'facebook_url'  => 'nullable|url|max:255',
            'instagram_url' => 'nullable|url|max:255',
            'careers_domain'=> 'nullable|string|max:255',
            'intake_email'  => 'nullable|email:rfc,strict|max:255',
        ]);

        $trialDays = $validated['trial_days'] ?? (int) config('billing.trial_days', 14);

        $business = Business::create([
            'name'          => $validated['business_name'],
            'slug'          => Str::slug($validated['business_name']) . '-' . Str::upper(Str::random(6)),
            'is_active'     => true,
            'trial_ends_at' => $trialDays > 0 ? now()->addDays($trialDays) : null,
        ]);

        // Optional owner login so the client can access their own dashboard.
        if (! empty($validated['owner_email'])) {
            User::create([
                'name'        => $validated['owner_name'] ?: $validated['business_name'] . ' Owner',
                'email'       => $validated['owner_email'],
                'password'    => $validated['owner_password'] ?: Str::random(16),
                'business_id' => $business->id,
                'role'        => 'admin',
            ]);
        }

        // Optional starting plan (complimentary, non-Stripe).
        if (! empty($validated['plan'])) {
            $plan = Plan::where('slug', $validated['plan'])->first();
            if ($plan && ! $plan->isFree()) {
                Subscription::updateOrCreate(
                    ['business_id' => $business->id, 'stripe_subscription_id' => null],
                    ['plan_id' => $plan->id, 'status' => 'active', 'current_period_end' => now()->addYear()],
                );
            }
        }

        // Onboarding interview answers → careers domain on the business, source
        // URLs on the profile, then kick off automated business understanding.
        if (! empty($validated['careers_domain'])) {
            $domain = $this->normalizeDomain($validated['careers_domain']);
            if ($domain && ! Business::whereRaw('lower(careers_domain) = ?', [$domain])->exists()) {
                $business->forceFill(['careers_domain' => $domain])->save();
            }
        }
        $sources = array_filter([
            'website'      => $validated['website_url'] ?? null,
            'linkedin'     => $validated['linkedin_url'] ?? null,
            'facebook'     => $validated['facebook_url'] ?? null,
            'instagram'    => $validated['instagram_url'] ?? null,
            'intake_email' => $validated['intake_email'] ?? null,
        ]);
        if ($sources !== []) {
            $profile = app(\App\Services\BusinessProfileService::class)->for($business);
            $profile->assessment_metadata = array_merge((array) $profile->assessment_metadata, ['sources' => $sources]);
            $profile->save();

            if (! empty($sources['website'])) {
                \App\Jobs\UnderstandBusinessJob::dispatch($business->id);
            }
        }

        $this->audit('admin.tenant.created', "Created client {$business->name}", $business);

        return redirect()->route('admin.tenant', $business->id)
            ->with('status', "Client \"{$business->name}\" created. Manage their marketing below."
                . (! empty($sources['website']) ? ' Reading their website now — profile will fill in automatically.' : ''));
    }

    /**
     * Operator adds a team member login to a client business — this is how hired
     * staff (and the client's own owner) get web access. Operator-created
     * accounts are trusted, so we pre-verify the email.
     */
    public function addUser(Request $request, Business $business)
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email:rfc,strict|unique:users,email',
            'password' => 'required|string|min:8',
        ]);

        $user = User::create([
            'name'        => $validated['name'],
            'email'       => $validated['email'],
            'password'    => $validated['password'],
            'business_id' => $business->id,
            // users_role_check constraint allows only superadmin|admin|user
            'role'        => 'user',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $this->audit('admin.tenant.user_added', "Added team member {$user->email} to {$business->name}", $business, ['user' => $user->id]);

        return back()->with('status', "Added {$user->name} to {$business->name}.");
    }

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
            'plans'      => Plan::active()->get(),
            'stats'      => [
                'total'        => Business::count(),
                'active'       => Business::where('is_active', true)->count(),
                'suspended'    => Business::where('is_active', false)->count(),
                'subscribed'   => Subscription::whereIn('status', ['active', 'trialing'])->distinct('business_id')->count('business_id'),
                'ai_spend_mtd' => round((float) \Illuminate\Support\Facades\DB::table('ai_usage')
                    ->where('created_at', '>=', now()->startOfMonth())->sum('cost_usd'), 2),
            ],
        ]);
    }

    /** Single-tenant detail: usage, plan, users, lifecycle actions. */
    public function show(Business $business)
    {
        $business->load(['subscription.plan', 'users']);

        $profile = app(\App\Services\BusinessProfileService::class)->for($business->id);
        $brandVoice = is_array($profile->brand_voice) ? ($profile->brand_voice['operator_guidance'] ?? '') : '';

        // Live onboarding checklist — each item is a real existence check so the
        // operator can see at a glance what still needs setting up for this client.
        $credentials = app(\App\Services\ApiCredentialService::class);
        $checklist = [
            'Business profile / brand voice set' => $brandVoice !== '' || ! empty($profile->brand_voice),
            'Social account connected'           => \App\Models\SocialAccount::where('business_id', $business->id)->exists(),
            'Telegram bot configured'            => $credentials->source('TELEGRAM_BOT_TOKEN', $business->id) === 'business',
            'Owner/staff login exists'           => \App\Models\User::where('business_id', $business->id)->exists(),
            'First campaign created'             => \App\Models\Campaign::where('business_id', $business->id)->exists(),
        ];

        $readiness = app(\App\Governance\ClientReadinessService::class)->assess($business, fresh: true);
        $promotion = app(\App\Governance\AutonomyPromoter::class)->assess($business);

        return view('admin.tenant', [
            'promotion'  => $promotion,
            'business'   => $business,
            'snapshot'   => $this->gate->snapshot($business),
            'plans'      => Plan::active()->get(),
            'brandVoice' => $brandVoice,
            'checklist'  => $checklist,
            'readiness'  => $readiness,
            'autonomy'   => [
                'configured' => $business->autonomyLevel(),
                'effective'  => $business->effectiveAutonomyLevel(),
                'ceiling'    => \App\Governance\AutonomyLevel::from($readiness['ceiling']),
                'options'    => \App\Governance\AutonomyLevel::cases(),
            ],
        ]);
    }

    /**
     * Set how autonomous a client's agents may be.
     *
     * The readiness ceiling is enforced HERE, server-side — the operator may
     * select a level the client is not ready for, and we accept the intent but
     * say plainly that policy will keep capping it until the blocking checks
     * pass. That is friendlier than rejecting the form, and it is safe because
     * AutonomyPolicy re-applies the cap on every decision anyway.
     */
    public function setAutonomy(Request $request, Business $business)
    {
        $validated = $request->validate([
            'autonomy_level' => ['required', 'string', \Illuminate\Validation\Rule::in(
                array_column(\App\Governance\AutonomyLevel::cases(), 'value')
            )],
        ]);

        $requested = \App\Governance\AutonomyLevel::from($validated['autonomy_level']);
        $previous  = $business->autonomyLevel();

        $business->forceFill(['autonomy_level' => $requested->value])->save();

        $readinessService = app(\App\Governance\ClientReadinessService::class);
        $readinessService->forget($business);
        $ceiling = $readinessService->autonomyCeiling($business->fresh());

        $this->audit(
            'admin.tenant.autonomy_changed',
            "Autonomy for {$business->name}: {$previous->label()} → {$requested->label()}",
            $business,
            ['from' => $previous->value, 'to' => $requested->value, 'ceiling' => $ceiling->value],
        );

        app(\App\Governance\DecisionJournal::class)->recordAutonomyChange(
            business:     $business,
            from:         $previous,
            to:           $requested,
            decidedBy:    \App\Models\DecisionRecord::BY_OPERATOR,
            decidedByRef: $request->user()?->email,
            rationale:    $requested->isAtMost($ceiling)
                ? 'Operator decision.'
                : "Operator decision; policy will cap it at {$ceiling->label()} until readiness allows.",
            evidence:     ['readiness_ceiling' => $ceiling->value],
        );

        if (! $requested->isAtMost($ceiling)) {
            return back()->with('status',
                "Saved {$requested->label()}, but this client is not ready for it yet — "
                . "policy will keep it at {$ceiling->label()} until the blocking readiness checks pass."
            );
        }

        return back()->with('status', "{$business->name} is now set to {$requested->label()}.");
    }

    /**
     * Apply an earned-autonomy promotion.
     *
     * Deliberately operator-driven: AutonomyPromoter recommends, a person
     * decides. Reducing autonomy is safe enough to automate (DriftDetector
     * does); raising it means publishing to a client's audience unattended,
     * which the agency owner should choose on purpose.
     */
    public function promoteAutonomy(Request $request, Business $business)
    {
        $result = app(\App\Governance\AutonomyPromoter::class)
            ->promote($business, $request->user()?->email ?? 'operator');

        if (! $result['promoted']) {
            return back()->with('error', 'Not eligible yet: ' . $result['reason']);
        }

        $this->audit(
            'admin.tenant.autonomy_promoted',
            "Autonomy for {$business->name} promoted on observed reliability",
            $business,
            $result,
        );

        return back()->with('status', sprintf(
            '%s promoted to %s on observed reliability.',
            $business->name,
            \App\Governance\AutonomyLevel::from($result['to'])->label(),
        ));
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

    /**
     * Permanently delete a client and ALL their data (fresh start). Requires the
     * operator to type the business name exactly as a safety interlock. Superadmins
     * are never deleted. Shares TenantPurgeService with the CLI + self-serve delete.
     */
    public function purgeTenant(Request $request, Business $business, TenantPurgeService $purge)
    {
        $validated = $request->validate(['confirm_name' => 'required|string']);

        if (trim($validated['confirm_name']) !== $business->name) {
            return back()->with('error', 'The name you typed does not match this client exactly. Nothing was deleted.');
        }

        $name = $business->name;
        $id   = $business->id;

        try {
            $deleted = $purge->purge($business);
        } catch (\Throwable $e) {
            Log::error('Tenant purge failed', ['business' => $id, 'error' => $e->getMessage()]);
            return back()->with('error', 'Could not complete the deletion. Please try again or check the logs.');
        }

        SystemEvent::emit(
            'admin.tenant.purged',
            "Purged client {$name} ({$id}) — " . array_sum($deleted) . ' rows deleted',
            'warning',
            'admin',
            null,
            Business::class,
            ['business_id' => $id, 'deleted' => $deleted, 'operator' => Auth::id()],
        );

        return redirect()->route('admin.tenants')
            ->with('status', "Client \"{$name}\" and all their data were permanently deleted.");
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

    /**
     * Operator sets a client's brand voice. It's a first-class profile dimension
     * that BusinessProfileService::contextFor() injects into every content-
     * generation prompt — so this immediately shapes the client's AI output,
     * without waiting for AI onboarding to infer it.
     */
    public function setBrandVoice(Request $request, Business $business)
    {
        $validated = $request->validate(['brand_voice' => 'nullable|string|max:4000']);

        $profile = app(\App\Services\BusinessProfileService::class)->for($business->id);
        $existing = is_array($profile->brand_voice) ? $profile->brand_voice : [];
        $existing['operator_guidance'] = trim((string) $validated['brand_voice']);
        $profile->forceFill(['brand_voice' => array_filter($existing)])->save();

        $this->audit('admin.tenant.brand_voice', "Updated brand voice for {$business->name}", $business);

        return back()->with('status', "Brand voice updated for {$business->name}.");
    }

    /**
     * ComplianceFilterService::resolveDomain() reads settings.compliance_domain
     * but nothing ever wrote it — no seeder, no onboarding step, no UI field
     * existed anywhere, so resolveDomain() fell back to 'general' for every
     * tenant. 'general's regex arrays are empty, so the entire deterministic
     * compliance layer was a silent no-op for every business, including a
     * healthcare clinic whose 'healthcare_pk' ruleset was fully built and
     * unreachable. This is the field that turns it on.
     */
    public function setComplianceDomain(Request $request, Business $business)
    {
        $validated = $request->validate([
            'compliance_domain' => 'required|string|in:' . implode(',', array_keys(\App\Services\ComplianceFilterService::availableDomains())),
        ]);

        $settings = $business->settings ?? [];
        $settings['compliance_domain'] = $validated['compliance_domain'];
        $business->update(['settings' => $settings]);

        $this->audit('admin.tenant.compliance_domain', "Set compliance domain to {$validated['compliance_domain']} for {$business->name}", $business);

        return back()->with('status', "Compliance domain updated for {$business->name}.");
    }

    /**
     * Operator sets (or clears) a client's custom careers domain. The value is
     * normalised to a bare hostname (scheme/path/port/www stripped) so it matches
     * what ResolveCareersDomain compares the incoming Host against. Enforces the
     * DB-level unique constraint with a friendly message before hitting it.
     */
    public function setCareersDomain(Request $request, Business $business)
    {
        $request->validate(['careers_domain' => 'nullable|string|max:255']);

        $raw = trim((string) $request->input('careers_domain', ''));
        $domain = $raw === '' ? null : $this->normalizeDomain($raw);
        if ($raw !== '' && $domain === null) {
            return back()->with('error', 'Please enter a valid domain like careers.yourcompany.com (no http://, no path).');
        }

        if ($domain !== null) {
            $taken = Business::whereRaw('lower(careers_domain) = ?', [$domain])
                ->where('id', '!=', $business->id)->exists();
            if ($taken) {
                return back()->with('error', 'That domain is already assigned to another client.');
            }
        }

        $old = $business->careers_domain;
        $business->forceFill(['careers_domain' => $domain])->save();

        // Bust the routing cache for both the old and new host so the change is live.
        foreach (array_filter([$old, $domain]) as $h) {
            Cache::forget('careers-domain:' . $h);
        }

        $this->audit('admin.tenant.careers_domain', "Set careers domain for {$business->name} to " . ($domain ?: 'none'), $business, ['domain' => $domain]);

        return back()->with('status', $domain ? "Careers domain set to {$domain}." : 'Careers domain cleared.');
    }

    /** Normalize user input to a bare lowercase hostname, or null if invalid. */
    private function normalizeDomain(string $raw): ?string
    {
        $raw = trim(strtolower($raw));
        $raw = (string) preg_replace('#^https?://#', '', $raw); // strip scheme
        $raw = (string) preg_replace('#/.*$#', '', $raw);        // strip any path
        $raw = (string) preg_replace('#:\d+$#', '', $raw);       // strip port
        $raw = (string) preg_replace('/^www\./', '', $raw);      // ignore www.
        $raw = trim($raw, '.');

        return preg_match('/^(?=.{1,253}$)([a-z0-9](-?[a-z0-9])*\.)+[a-z]{2,}$/', $raw) ? $raw : null;
    }

    /** Re-run automated website understanding for this client. */
    public function rescanWebsite(Request $request, Business $business)
    {
        $profile = app(\App\Services\BusinessProfileService::class)->for($business);
        $website = (string) data_get($profile->assessment_metadata, 'sources.website', '');
        if ($website === '') {
            return back()->with('error', 'No website URL stored for this client — add one when creating the client or via the interview.');
        }

        \App\Jobs\UnderstandBusinessJob::dispatch($business->id);
        $this->audit('admin.tenant.rescan', "Re-scanning website for {$business->name}", $business, ['website' => $website]);

        return back()->with('status', "Re-reading {$website} — profile and knowledge will refresh shortly.");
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
