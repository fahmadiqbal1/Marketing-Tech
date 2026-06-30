<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Campaign;
use App\Models\ContentCalendar;
use App\Models\SocialAccount;
use App\Models\SystemEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AccountController extends Controller
{
    /** Account & data management page (export + danger zone). */
    public function show(Request $request)
    {
        return view('account.index', [
            'business' => $request->user()->business,
        ]);
    }

    /**
     * GDPR data export — a JSON download of the tenant's own data.
     * Secrets (API keys, OAuth tokens) are deliberately excluded.
     */
    public function export(Request $request): StreamedResponse
    {
        $user     = $request->user();
        $business = $user->business;
        abort_unless($business, 404);

        $data = [
            'exported_at' => now()->toIso8601String(),
            'business'    => $business->only(['id', 'name', 'slug', 'is_active', 'trial_ends_at', 'created_at']),
            'users'       => $business->users()->get(['id', 'name', 'email', 'role', 'email_verified_at', 'created_at']),
            'subscription'=> optional($business->subscription)->only(['plan_id', 'status', 'current_period_end', 'trial_ends_at', 'created_at']),
            'social_accounts' => SocialAccount::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->get(['id', 'platform', 'handle', 'connection_healthy', 'last_tested_at', 'created_at']),
            'campaigns' => Campaign::withoutGlobalScopes()->where('business_id', $business->id)->get(),
            'content_calendar' => ContentCalendar::withoutGlobalScopes()->where('business_id', $business->id)
                ->get(['id', 'platform', 'title', 'draft_content', 'moderation_status', 'scheduled_at', 'status', 'created_at']),
        ];

        SystemEvent::emit('account.data_exported', "Data export by {$user->email}", 'info', 'account', $business->id, Business::class);

        $filename = 'marketing-tech-export-' . $business->slug . '-' . now()->format('Ymd') . '.json';

        return response()->streamDownload(function () use ($data) {
            echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        }, $filename, ['Content-Type' => 'application/json']);
    }

    public function confirmDelete(Request $request)
    {
        return view('account.delete', ['business' => $request->user()->business]);
    }

    /**
     * Permanently delete the tenant: all business-scoped rows, users, and the
     * business itself. Requires the operator's password as confirmation.
     */
    public function destroy(Request $request)
    {
        $user     = $request->user();
        $business = $user->business;
        abort_unless($business, 404);

        $request->validate(['password' => 'required']);
        if (! Hash::check($request->input('password'), $user->password)) {
            return back()->withErrors(['password' => 'That password is incorrect.']);
        }

        $businessId = $business->id;
        $email      = $user->email;

        try {
            DB::transaction(function () use ($businessId) {
                // Delete every row keyed to this tenant (Postgres-specific introspection),
                // then the business itself. Child tables without business_id are removed
                // via ON DELETE CASCADE from their business-scoped parents.
                $tables = DB::select(
                    "select table_name from information_schema.columns
                     where column_name = 'business_id' and table_schema = 'public'"
                );
                foreach ($tables as $t) {
                    DB::table($t->table_name)->where('business_id', $businessId)->delete();
                }
                DB::table('businesses')->where('id', $businessId)->delete();
            });
        } catch (\Throwable $e) {
            Log::error('Account deletion failed', ['business' => $businessId, 'error' => $e->getMessage()]);
            return back()->with('error', 'We could not complete the deletion. Please contact support.');
        }

        Log::warning('Tenant self-deleted account', ['business' => $businessId, 'email' => $email]);

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/register')->with('status', 'Your account and all associated data have been permanently deleted.');
    }
}
