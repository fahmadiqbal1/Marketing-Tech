<?php

use App\Http\Controllers\AgentController;
use App\Http\Middleware\EnsureActiveBusiness;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureOnboarded;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Agent System Routes
| Loaded by bootstrap/app.php withRouting(then:) under the 'web' middleware group.
|--------------------------------------------------------------------------
|
| Every route here is private tenant data (instructions, results, tool steps,
| workflows), so it sits behind the SAME session + tenant stack as /dashboard:
| authenticated, active (not suspended), a real tenant (no tenant-less login),
| verified, onboarded. Jobs and workflows are then tenant-scoped by BusinessScope;
| a platform operator (superadmin) keeps cross-tenant support access.
|
| There is deliberately no shared-token path. An optional token that is a no-op
| when unset made every write here anonymous by default, and a shared token is
| not tenant identity anyway. API keys are saved through the owner-only
| POST /dashboard/api/settings, not here.
*/

Route::prefix('agent')->name('agent.')
    ->middleware(['auth', EnsureActiveBusiness::class, EnsureEmailVerified::class, EnsureOnboarded::class])
    ->group(function () {

    Route::get('/', [AgentController::class, 'index'])->name('index');

    // UUIDs are alphanumeric with hyphens; allow any non-slash string
    Route::get('/status/{id}', [AgentController::class, 'status'])->name('status')
        ->where('id', '[0-9a-f\-]+');
    Route::get('/tasks',  [AgentController::class, 'taskList'])->name('tasks');
    Route::get('/config', [AgentController::class, 'getConfig'])->name('config');

    Route::get('/workflows/{id}', [AgentController::class, 'workflowStatus'])->name('workflows.status')
        ->where('id', '[0-9a-f\-]+');

    // State-mutating endpoints (throttled).
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/run',          [AgentController::class, 'run'])->name('run');
        Route::post('/pause/{id}',   [AgentController::class, 'pause'])->name('pause')
            ->where('id', '[0-9a-f\-]+');
        Route::post('/resume/{id}',  [AgentController::class, 'resume'])->name('resume')
            ->where('id', '[0-9a-f\-]+');
        Route::post('/workflows',    [AgentController::class, 'createWorkflow'])->name('workflows.create');
    });
});
