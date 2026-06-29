<?php

use App\Http\Controllers\AgentController;
use App\Http\Middleware\CheckAgentToken;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Agent System Routes
| Loaded by bootstrap/app.php withRouting(then:) under the 'web' middleware group.
|--------------------------------------------------------------------------
*/

Route::prefix('agent')->name('agent.')->group(function () {

    // UI (no auth required)
    Route::get('/', [AgentController::class, 'index'])->name('index');

    // Read-only (status / listing / config — no auth required)
    // UUIDs are alphanumeric with hyphens; allow any non-slash string
    Route::get('/status/{id}', [AgentController::class, 'status'])->name('status')
        ->where('id', '[0-9a-f\-]+');
    Route::get('/tasks',  [AgentController::class, 'taskList'])->name('tasks');
    Route::get('/config', [AgentController::class, 'getConfig'])->name('config');

    // Workflow DAG (read-only status — no auth)
    Route::get('/workflows/{id}', [AgentController::class, 'workflowStatus'])->name('workflows.status')
        ->where('id', '[0-9a-f\-]+');

    // State-mutating endpoints: throttled + optional token auth
    Route::middleware(['throttle:10,1', CheckAgentToken::class])->group(function () {
        Route::post('/run',          [AgentController::class, 'run'])->name('run');
        Route::post('/pause/{id}',   [AgentController::class, 'pause'])->name('pause')
            ->where('id', '[0-9a-f\-]+');
        Route::post('/resume/{id}',  [AgentController::class, 'resume'])->name('resume')
            ->where('id', '[0-9a-f\-]+');
        Route::post('/update-api',   [AgentController::class, 'updateApi'])->name('update-api');
        Route::post('/workflows',    [AgentController::class, 'createWorkflow'])->name('workflows.create');
    });
});
