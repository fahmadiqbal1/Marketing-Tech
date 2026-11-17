<?php

return [
    'window_hours' => (int) env('SLO_WINDOW_HOURS', 24),
    'targets' => [
        'agent_success_rate' => (float) env('SLO_AGENT_SUCCESS_RATE', 99.0),
        'workflow_success_rate' => (float) env('SLO_WORKFLOW_SUCCESS_RATE', 99.0),
        'telegram_delivery_rate' => (float) env('SLO_TELEGRAM_DELIVERY_RATE', 99.5),
        'telegram_p95_latency_seconds' => (int) env('SLO_TELEGRAM_P95_LATENCY_SECONDS', 120),
        'publish_success_rate' => (float) env('SLO_PUBLISH_SUCCESS_RATE', 99.0),
    ],
];
