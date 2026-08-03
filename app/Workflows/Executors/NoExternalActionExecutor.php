<?php

namespace App\Workflows\Executors;

use App\Models\ExecutionReceipt;
use App\Models\Workflow;
use App\Workflows\ExecutionEnvelope;

/**
 * Default executor for workflow types that produce artifacts but take no
 * external action of their own (their outputs reach the world through the
 * normal approval → calendar → publish pipeline).
 *
 * This exists so "execution" is never a silent no-op: the workflow records an
 * explicit, operator-visible receipt stating that nothing external was due.
 * That is the difference between "we did nothing, on purpose, and said so" and
 * the previous behaviour of claiming completion for an action never performed.
 */
class NoExternalActionExecutor implements WorkflowExecutor
{
    public function execute(Workflow $workflow, ExecutionEnvelope $envelope): ExecutionReceipt
    {
        [$claimed, $existing] = ExecutionReceipt::forEnvelope(
            envelope:    $envelope,
            operation:   'workflow.execute',
            kind:        ExecutionReceipt::KIND_NO_EXTERNAL_ACTION,
            keyParts:    [$workflow->status, (string) $workflow->retry_count],
            subjectType: Workflow::class,
            subjectId:   $workflow->id,
        );

        // Replay: a previous attempt already settled this exact execution.
        if ($claimed === null && $existing !== null) {
            return $existing;
        }

        $receipt = $claimed ?? $existing;

        return $receipt->skip(
            "No external executor registered for workflow type '{$workflow->type}'. "
            . 'Outputs are delivered through the approval and publishing pipeline.'
        );
    }
}
