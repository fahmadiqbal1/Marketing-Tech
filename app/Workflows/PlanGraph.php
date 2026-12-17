<?php

namespace App\Workflows;

use InvalidArgumentException;

/**
 * Turns the dependencies a plan DECLARES into ones the scheduler can honour, or refuses the plan.
 *
 * A task's dependency used to be copied verbatim into `depends_on_task_id`. For an LLM-written
 * plan that is whatever the model felt like writing ("research", 0, "task_1"): task ids do not
 * exist yet at planning time, so the value matched nothing. The scheduler then treated the
 * dependency as missing, marked the task `skipped`, and review only counted `failed` tasks, so
 * a workflow that had dropped part of its own plan reported "completed". For a caller-supplied
 * DAG an out-of-range `depends_on_step` was silently ignored, so the step ran immediately,
 * ahead of the work it was meant to wait for.
 *
 * Both are the same failure (a plan whose dependencies do not resolve), so both resolve here and
 * throw, rather than guess.
 */
final class PlanGraph
{
    private const TASK_TYPES = ['agent_run', 'skill_exec', 'media_process'];

    /**
     * Resolve an LLM plan's `depends_on` (the NAME of another task, or its 0-based position, or
     * null) to task positions.
     *
     * @param  array<int,array<string,mixed>> $tasks
     * @return array<int,?int> position => position it depends on (null = none)
     * @throws InvalidArgumentException when the plan cannot be executed as written
     */
    public static function fromNamedTasks(array $tasks): array
    {
        if ($tasks === [] || array_keys($tasks) !== range(0, count($tasks) - 1)) {
            throw new InvalidArgumentException('the plan has no tasks, or they are not a list');
        }

        $positionByName = [];
        foreach ($tasks as $i => $task) {
            $name = $task['name'] ?? null;
            if (! is_string($name) || trim($name) === '') {
                throw new InvalidArgumentException("task {$i} has no name");
            }
            if (isset($positionByName[$name])) {
                // Names key the workflow's output, so a duplicate would silently overwrite a result.
                throw new InvalidArgumentException("task name \"{$name}\" is used twice");
            }
            if (! in_array($task['type'] ?? null, self::TASK_TYPES, true)) {
                throw new InvalidArgumentException("task \"{$name}\" has an unknown type");
            }
            $positionByName[$name] = $i;
        }

        $dependsOn = [];
        foreach ($tasks as $i => $task) {
            $ref = $task['depends_on'] ?? null;

            if ($ref === null || $ref === '') {
                $dependsOn[$i] = null;
            } elseif (is_string($ref) && isset($positionByName[$ref])) {
                // A name always wins over a position, even a numeric-looking one.
                $dependsOn[$i] = $positionByName[$ref];
            } elseif (is_int($pos = self::asPosition($ref)) && isset($tasks[$pos])) {
                $dependsOn[$i] = $pos;
            } else {
                $shown = is_scalar($ref) ? (string) $ref : gettype($ref);
                throw new InvalidArgumentException("task \"{$task['name']}\" depends on \"{$shown}\", which is not a task in this plan");
            }
        }

        self::assertAcyclic($dependsOn, fn (int $i) => '"' . $tasks[$i]['name'] . '"');

        return $dependsOn;
    }

    /**
     * Validate a caller-supplied DAG's `depends_on_step` (0-based step index).
     *
     * @param  array<int,array<string,mixed>> $steps
     * @return array<int,?int> position => position it depends on (null = none)
     * @throws InvalidArgumentException
     */
    public static function fromSteps(array $steps): array
    {
        // Positions are what the caller's `depends_on_step` indexes. Keys that are not 0..n-1
        // (e.g. [1 => ..., 0 => ...] or string keys) would attach a dependency to the wrong step.
        if ($steps !== [] && array_keys($steps) !== range(0, count($steps) - 1)) {
            throw new InvalidArgumentException('the steps must be a plain list');
        }

        $dependsOn = [];
        foreach ($steps as $i => $step) {
            $ref = $step['depends_on_step'] ?? null;

            $ref = self::asPosition($ref);

            if ($ref === null) {
                $dependsOn[$i] = null;
            } elseif (is_int($ref) && $ref >= 0 && $ref < count($steps)) {
                $dependsOn[$i] = $ref;
            } else {
                $shown = is_scalar($ref) ? (string) $ref : gettype($ref);
                throw new InvalidArgumentException("step {$i} depends on step \"{$shown}\", which does not exist");
            }
        }

        self::assertAcyclic($dependsOn, fn (int $i) => "step {$i}");

        return $dependsOn;
    }

    /**
     * A step/position reference as the integer it means, or the value unchanged when it is not one.
     * The API validates `depends_on_step` as `integer`, which also admits "1" and 1.0.
     */
    private static function asPosition(mixed $ref): mixed
    {
        if (is_string($ref) && ctype_digit($ref)) {
            return (int) $ref;
        }

        if (is_float($ref) && is_finite($ref) && floor($ref) === $ref && $ref >= 0 && $ref < PHP_INT_MAX) {
            return (int) $ref;
        }

        return $ref;
    }

    /** @param array<int,?int> $dependsOn */
    private static function assertAcyclic(array $dependsOn, callable $label): void
    {
        foreach ($dependsOn as $start => $_) {
            $seen = [$start => true];

            for ($at = $dependsOn[$start]; $at !== null; $at = $dependsOn[$at] ?? null) {
                if (isset($seen[$at])) {
                    throw new InvalidArgumentException($label($start) . ' depends on itself, directly or through other tasks');
                }
                $seen[$at] = true;
            }
        }
    }
}
