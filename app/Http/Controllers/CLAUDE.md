# Controller & API Rules — Marketing-Tech

> Domain-specific rules for DashboardController and API endpoints.
> Root rules: @../../CLAUDE.md

---

## Controller Model Imports
Before adding a method that uses a Model directly, check the `use` statements at the top.
`Candidate` and `ContentItem` were missing from `DashboardController` and caused fatal errors.
```bash
grep 'use App\\Models' app/Http/Controllers/DashboardController.php
```

## Knowledge Category Mismatch
`AgentSkillsSeeder` stores entries under category `agent-skills`, NOT the agent's own name.
When querying knowledge counts per agent, check BOTH:
- `category = 'agent-skills'` WHERE `title LIKE '%agentname%'`
- `category = agentname` directly

## DashboardStatsService — Pagination Hybrid Pattern
When a method needs BOTH paginated data AND summary aggregates:
- Use `rescueArray` (not `rescuePaginated`) so you can return extra keys alongside pagination
- Call `$query->paginate($perPage)` inside the callback, then `array_merge($paginator->toArray(), [...])`
- Compute global counts in separate unfiltered queries so filter cards always show totals
- Fallback array must include `data: [], current_page: 1, last_page: 1, total: 0`

## Search Must Use Grouped Closure
Ungrouped `orWhere` escapes any preceding `AND` conditions:
```php
// WRONG — orWhere escapes the category filter
$query->where('title', 'ilike', "%{$s}%")->orWhere('content', 'ilike', "%{$s}%");

// CORRECT — closure keeps OR inside the AND
$query->where(function ($q) use ($s) {
    $q->where('title', 'ilike', "%{$s}%")->orWhere('content', 'ilike', "%{$s}%");
});
```
Apply this pattern to any multi-column search that combines with other filters.

## Rate Limiting Tiers (routes/web.php)
Split `Route::prefix('api')` into three throttle groups:
- `throttle:60,1` — all GET/polling endpoints
- `throttle:10,1` — write/action endpoints (CRUD, approvals, settings)
- `throttle:5,1` — heavy ops (GitHub import, social post dispatch)
Outer `auth` middleware (Laravel session) is applied to the entire `/dashboard` group. Throttle goes on inner groups only.

## top_failure_reason Aggregation Pattern
```php
$topReason = AgentJob::where('status', 'failed')
    ->whereNotNull('error_message')
    ->latest()->limit(20)
    ->pluck('error_message')
    ->groupBy(fn ($m) => Str::limit($m, 60))
    ->sortByDesc(fn ($g) => $g->count())
    ->keys()->first();
```
Add `use Illuminate\Support\Str;`. Returns null if no failures — always guard with `?? null`.

## Social API Publish Pattern (2026-08-19: delegates to SocialPublisher)
`apiPublishCalendarEntry()` no longer talks to `SocialPlatformService` directly. It used to
(check `SOCIAL_AUTO_POST_ENABLED`, resolve the account via an unscoped `SocialAccount::connected()
->forPlatform($p)->first()`, fabricate `rand()` metrics as a fake "simulated" success) — that
duplicated, and diverged from, `SocialPublisher`, which is the actual single path to a live post
(tenant-scoped account resolution, execution-receipt idempotency, the autonomy/policy gate).
Now: call `SocialPublisher::publishEntry($entry)`, inspect `outcome`, map
`PUBLISHED|SIMULATED|DUPLICATE` to a 200 and anything else to a 422 with `reason`.
`ContentCalendar.status` gets `'simulated'` (not `'published'`) for a dry-run outcome — added
2026-08-19 specifically so a fabricated publish can never read as a real one. Do not reintroduce
a second publish path here; if the dashboard needs different UX, change `SocialPublisher`'s
return contract, not this controller.
