<?php

namespace App\Services\Skills;

use App\Models\SkillRegistry;
use App\Skills\SkillInterface;
use App\Models\WorkflowLog;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * EXPERIMENTAL / RETIRED FOR NOW (2026-08-19 remediation plan, decided with
 * the product owner) — this executes skill_exec WorkflowTasks, but the only
 * producer of that task type is WorkflowDispatcher::dispatch(), which has
 * zero callers anywhere in the codebase. The live workflow entrypoint
 * (AgentOrchestrator::dispatchWorkflow()) hardcodes 'agent_run' and never
 * reaches this class. The 6 specialised agents' RAG-retrieved skill
 * manifests (AgentSkillsSeeder, category='agent-skills') are the real,
 * working skills system today. Do not wire this back up without a fresh
 * decision — it would mean running a second, unvalidated skills system
 * alongside the one that's actually proven in production.
 */
class SkillExecutorService
{
    /** @var array<string, SkillInterface> */
    private array $runtimeCache = [];

    /**
     * Execute a skill by name with parameter validation and permission enforcement.
     */
    public function execute(string $skillName, array $params, ?string $workflowId = null): array
    {
        // Second, independent guard (the first is in WorkflowTaskRunner).
        // The class docblock above reasoned this was unreachable because
        // WorkflowDispatcher has no callers — an adversarial audit
        // (2026-08-21) showed that was incomplete: the LLM planner prompt
        // offered skill_exec as a task type, giving a live path in. Guarding
        // at the service boundary means ANY caller, present or future, hits
        // the retirement decision rather than relying on it being unreachable.
        if (! config('agents.executable_skills_enabled', false)) {
            throw new \RuntimeException(
                "Executable skills are disabled (attempted: {$skillName}). This system is retired "
                . 'pending a governed skill framework; see config/agents.php executable_skills_enabled.'
            );
        }

        $registry = SkillRegistry::where('name', $skillName)->where('is_active', true)->first();

        if (! $registry) {
            throw new \RuntimeException("Skill not found or inactive: {$skillName}");
        }

        // Validate input against JSON Schema
        $this->validateParams($skillName, $params, $registry->input_schema ?? []);

        // Check required services are available
        $this->assertServicesAvailable($registry->required_services ?? []);

        // Resolve skill instance
        $skill = $this->resolveSkill($registry->class);

        $startedAt = microtime(true);

        try {
            Log::info("Executing skill", ['skill' => $skillName, 'workflow' => $workflowId]);

            $result = $skill->execute($params, $workflowId);

            $durationMs = (microtime(true) - $startedAt) * 1000;
            $registry->incrementUsage($durationMs);

            Log::info("Skill executed", ['skill' => $skillName, 'duration_ms' => round($durationMs)]);

            return $result;

        } catch (\Throwable $e) {
            Log::error("Skill execution failed", ['skill' => $skillName, 'error' => $e->getMessage()]);
            throw new \RuntimeException("Skill '{$skillName}' failed: " . $e->getMessage(), 0, $e);
        }
    }

    /**
     * List all active skills, optionally filtered by category.
     */
    public function list(?string $category = null): array
    {
        $query = SkillRegistry::where('is_active', true);
        if ($category) {
            $query->where('category', $category);
        }
        return $query->orderBy('name')->get()->toArray();
    }

    /**
     * Register all skill classes from the registry into the database.
     * Run this on deploy to sync code with DB.
     *
     * Governance rules enforced here (Stage 9):
     *   - Skill names must be snake_case or kebab-case
     *   - Skill names must NOT contain platform-specific keywords
     *   - If a name clash exists with a different class, it is skipped (not overwritten)
     */
    public function syncRegistry(): void
    {
        $skillClasses = config('skills.registered', []);
        $synced = 0;
        $skipped = 0;

        foreach ($skillClasses as $class) {
            if (! class_exists($class)) {
                Log::warning("Skill class not found", ['class' => $class]);
                $skipped++;
                continue;
            }

            /** @var SkillInterface $instance */
            $instance = app($class);
            $name     = $instance->getName();

            // ── Governance: validate name ──────────────────────────────
            try {
                $this->validateSkillName($name);
            } catch (\InvalidArgumentException $e) {
                Log::warning("Skill rejected by governance", ['name' => $name, 'class' => $class, 'reason' => $e->getMessage()]);
                $skipped++;
                continue;
            }

            // ── Governance: no class hijacking ─────────────────────────
            $existing = SkillRegistry::where('name', $name)->first();
            if ($existing && $existing->class !== $class) {
                Log::warning("Skill name clash — skipping to prevent overwrite", [
                    'name'          => $name,
                    'existing_class'=> $existing->class,
                    'new_class'     => $class,
                ]);
                $skipped++;
                continue;
            }

            // category is only ever set by SkillsRegistrySeeder's explicit
            // array (the 8 legacy skills); anything registered only via
            // config/skills.php had no category and would violate the
            // column's NOT NULL constraint on first sync (fixed to nullable
            // in the 2026-08-19 migration regardless). Derive a reasonable
            // default from the sub-namespace so a fresh sync doesn't leave
            // every new skill's category empty forever.
            $existingCategory = $existing?->category;
            $namespaceParts   = explode('\\', $class);
            $derivedCategory  = count($namespaceParts) > 3 ? strtolower($namespaceParts[2]) : 'general';

            SkillRegistry::updateOrCreate(
                ['name' => $name],
                [
                    'class'          => $class,
                    'category'       => $existingCategory ?? $derivedCategory,
                    'description'    => $instance->getDescription(),
                    'input_schema'   => $instance->getInputSchema(),
                    'is_active'      => true,
                ]
            );

            $synced++;
        }

        Log::info("Skills registry synced", ['synced' => $synced, 'skipped' => $skipped]);
    }

    /**
     * Validate that a skill name is platform-agnostic and properly formatted.
     *
     * @throws \InvalidArgumentException
     */
    private function validateSkillName(string $name): void
    {
        $platformKeywords = [
            'instagram', 'linkedin', 'tiktok', 'twitter', 'facebook',
            'youtube', 'pinterest', 'snapchat', 'google', 'meta',
        ];

        foreach ($platformKeywords as $keyword) {
            if (str_contains(strtolower($name), $keyword)) {
                throw new \InvalidArgumentException(
                    "Skill name '{$name}' contains platform-specific keyword '{$keyword}'. Use platform-agnostic names (e.g. 'creative-content' not 'instagram-creative')."
                );
            }
        }

        if (! preg_match('/^[a-z][a-z0-9_-]*$/', $name)) {
            throw new \InvalidArgumentException(
                "Skill name '{$name}' must be lowercase snake_case or kebab-case (e.g. 'my-skill' or 'my_skill')."
            );
        }
    }

    // ── Private helpers ───────────────────────────────────────────

    private function resolveSkill(string $class): SkillInterface
    {
        if (isset($this->runtimeCache[$class])) {
            return $this->runtimeCache[$class];
        }

        if (! class_exists($class)) {
            throw new \RuntimeException("Skill class does not exist: {$class}");
        }

        $skill = app($class);

        if (! $skill instanceof SkillInterface) {
            throw new \RuntimeException("Class {$class} does not implement SkillInterface");
        }

        $this->runtimeCache[$class] = $skill;
        return $skill;
    }

    private function validateParams(string $skillName, array $params, array $schema): void
    {
        if (empty($schema) || empty($schema['properties'])) {
            return;
        }

        $required = $schema['required'] ?? [];
        $rules    = [];

        foreach ($required as $field) {
            $rules[$field] = 'required';
        }

        foreach ($schema['properties'] as $field => $def) {
            $type = $def['type'] ?? 'string';
            $rule = [];

            if (in_array($field, $required)) {
                $rule[] = 'required';
            } else {
                $rule[] = 'nullable';
            }

            $rule[] = match ($type) {
                'integer' => 'integer',
                'number'  => 'numeric',
                'boolean' => 'boolean',
                'array'   => 'array',
                default   => 'string',
            };

            if (isset($def['enum'])) {
                $rule[] = 'in:' . implode(',', $def['enum']);
            }

            if (isset($def['minimum'])) {
                $rule[] = 'min:' . $def['minimum'];
            }

            if (isset($def['maximum'])) {
                $rule[] = 'max:' . $def['maximum'];
            }

            $rules[$field] = implode('|', $rule);
        }

        $validator = Validator::make($params, $rules);

        if ($validator->fails()) {
            throw new \InvalidArgumentException(
                "Skill '{$skillName}' invalid params: " . $validator->errors()->first()
            );
        }
    }

    private function assertServicesAvailable(array $services): void
    {
        $checks = [
            'ffmpeg'      => fn() => is_executable(config('agents.media.ffmpeg', '/usr/bin/ffmpeg')),
            'imagemagick' => fn() => is_executable(config('agents.media.imagemagick', '/usr/bin/convert')),
            'tesseract'   => fn() => is_executable(config('agents.media.tesseract', '/usr/bin/tesseract')),
            'clamav'      => fn() => $this->pingClamAV(),
        ];

        foreach ($services as $service) {
            $check = $checks[$service] ?? null;
            if ($check && ! $check()) {
                throw new \RuntimeException("Required service unavailable: {$service}");
            }
        }
    }

    private function pingClamAV(): bool
    {
        try {
            $socket = @fsockopen(
                config('agents.media.clamav_host', 'clamav'),
                config('agents.media.clamav_port', 3310),
                $errno, $errstr, 2
            );
            if ($socket) {
                fclose($socket);
                return true;
            }
            return false;
        } catch (\Throwable) {
            return false;
        }
    }
}
