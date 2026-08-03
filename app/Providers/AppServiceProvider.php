<?php

namespace App\Providers;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Shared infrastructure services
        $this->app->singleton(\App\Services\ApiCredentialService::class);

        // AI Services
        $this->app->singleton(\App\Services\AI\CostCalculatorService::class);
        $this->app->singleton(\App\Services\AI\OpenAIService::class);
        $this->app->singleton(\App\Services\AI\AnthropicService::class);
        $this->app->singleton(\App\Services\AI\AIRouter::class);
        $this->app->singleton(\App\Services\AI\SwarmOrchestratorService::class);

        // Dashboard
        $this->app->singleton(\App\Services\Dashboard\DashboardStatsService::class);

        // Telegram
        $this->app->singleton(\App\Services\Telegram\TelegramBotService::class);
        $this->app->singleton(\App\Services\Telegram\CommandHandler::class);

        // Media Pipeline
        $this->app->singleton(\App\Services\Media\FFmpegService::class);
        $this->app->singleton(\App\Services\Media\ImageService::class);
        $this->app->singleton(\App\Services\Media\OCRService::class);
        $this->app->singleton(\App\Services\Media\MediaPipelineService::class);

        // Security
        $this->app->singleton(\App\Services\Security\ClamAVService::class);
        $this->app->singleton(\App\Services\Security\WebhookAuthService::class);

        // Knowledge
        $this->app->singleton(\App\Services\Knowledge\VectorStoreService::class);
        $this->app->singleton(\App\Services\Knowledge\ContextGraphService::class);

        // Workflows
        $this->app->singleton(\App\Workflows\WorkflowDispatcher::class);
        $this->app->singleton(\App\Workflows\WorkflowStateMachine::class);
        $this->app->singleton(\App\Workflows\WorkflowTaskRunner::class);

        // Workflow executors — an unmapped type resolves to
        // NoExternalActionExecutor, which records an explicit receipt rather
        // than letting the execution state silently do nothing.
        $this->app->singleton(\App\Workflows\Executors\WorkflowExecutorRegistry::class, function () {
            return new \App\Workflows\Executors\WorkflowExecutorRegistry();
        });

        // Skills
        $this->app->singleton(\App\Services\Skills\SkillExecutorService::class);

        // Marketing
        $this->app->singleton(\App\Services\Marketing\CampaignService::class);

        // Growth
        $this->app->singleton(\App\Services\Growth\ExperimentationEngine::class);

        // Supervisor
        $this->app->singleton(\App\Services\Supervisor\SupervisorService::class);

        // Agents
        $this->app->singleton(\App\Agents\AgentOrchestrator::class);

        // Skill classes
        $this->app->bind(\App\Skills\ImageEnhanceSkill::class);
        $this->app->bind(\App\Skills\VideoExtractFramesSkill::class);
        $this->app->bind(\App\Skills\BackgroundRemoveSkill::class);
        $this->app->bind(\App\Skills\OcrExtractSkill::class);
        $this->app->bind(\App\Skills\LlmGenerateTextSkill::class);
        $this->app->bind(\App\Skills\ResumeParseSkill::class);
        $this->app->bind(\App\Skills\CandidateScoreSkill::class);
        $this->app->bind(\App\Skills\JobPostPublishSkill::class);
    }

    public function boot(): void
    {
        // Warn on missing/placeholder required configuration.
        // Read via config() (not env()) so this stays correct after config:cache,
        // when the .env file is no longer loaded into the request environment.
        if (app()->environment('production', 'staging')) {
            $defaultDb = config('database.default');
            $required = [
                'APP_KEY'     => config('app.key'),
                'DB_PASSWORD' => config("database.connections.{$defaultDb}.password"),
            ];
            foreach ($required as $key => $val) {
                $val = (string) $val;
                if (empty($val) || str_contains($val, 'CHANGE_ME')) {
                    Log::critical("Required config {$key} is missing or placeholder. Platform will not function correctly.");
                }
            }
        }

        foreach ([
            storage_path('app/temp'),
            storage_path('framework/cache/data'),
            storage_path('framework/sessions'),
            storage_path('framework/testing'),
            storage_path('framework/views'),
            storage_path('logs'),
        ] as $directory) {
            if (! is_dir($directory)) {
                @mkdir($directory, 0755, true);
            }
        }

        // Observability: surface every failed queue job as a critical SystemEvent
        // so operators see it on the dashboard's System Events page (and it can be
        // alerted on), instead of it dying silently in failed_jobs.
        \Illuminate\Support\Facades\Queue::failing(function (\Illuminate\Queue\Events\JobFailed $event) {
            \App\Models\SystemEvent::emit(
                type: 'queue.job_failed',
                message: $event->job->resolveName() . ' failed: ' . \Illuminate\Support\Str::limit($event->exception->getMessage(), 240),
                severity: 'critical',
                source: 'queue',
                payload: [
                    'connection' => $event->connectionName,
                    'queue'      => $event->job->getQueue(),
                    'exception'  => get_class($event->exception),
                ],
            );
        });
    }
}
