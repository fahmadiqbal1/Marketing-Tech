<?php

namespace App\Workflows\Executors;

/**
 * Resolves the executor responsible for a workflow type.
 *
 * ALWAYS returns an executor — there is no null branch. `resolveExecutor()`
 * used to return null for every type, which meant the execution state did
 * nothing and the workflow still advanced to observation and completion. Now an
 * unmapped type resolves to NoExternalActionExecutor, which writes an explicit
 * receipt saying so.
 */
class WorkflowExecutorRegistry
{
    /** @var array<string, class-string<WorkflowExecutor>> */
    private array $map = [];

    public function register(string $workflowType, string $executorClass): self
    {
        if (! is_subclass_of($executorClass, WorkflowExecutor::class)) {
            throw new \InvalidArgumentException(
                "{$executorClass} must implement " . WorkflowExecutor::class
            );
        }

        $this->map[$workflowType] = $executorClass;

        return $this;
    }

    public function resolve(string $workflowType): WorkflowExecutor
    {
        $class = $this->map[$workflowType] ?? NoExternalActionExecutor::class;

        return app($class);
    }

    public function has(string $workflowType): bool
    {
        return isset($this->map[$workflowType]);
    }

    /** @return array<string, class-string<WorkflowExecutor>> */
    public function all(): array
    {
        return $this->map;
    }
}
