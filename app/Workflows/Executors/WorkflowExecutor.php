<?php

namespace App\Workflows\Executors;

use App\Models\ExecutionReceipt;
use App\Models\Workflow;
use App\Workflows\ExecutionEnvelope;

/**
 * Performs the external action a workflow promised, and returns the receipt
 * that proves it happened (or explicitly proves that nothing external was due).
 *
 * A workflow may not leave the execution state without a settled receipt.
 */
interface WorkflowExecutor
{
    /**
     * @return ExecutionReceipt settled receipt (succeeded|simulated|skipped)
     * @throws \Throwable on a real failure — the workflow must then fail, not complete
     */
    public function execute(Workflow $workflow, ExecutionEnvelope $envelope): ExecutionReceipt;
}
