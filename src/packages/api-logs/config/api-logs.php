<?php

return [
    // Days a row of the API activity log is kept; the package's daily
    // `prune-api-activity-logs` entry removes older ones.
    'retention_days' => (int) env('API_LOGS_RETENTION_DAYS', 30),
];
