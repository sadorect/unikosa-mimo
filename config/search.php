<?php

return [
    // How long the record of who searched what is kept. A daily task deletes older rows.
    'log_retention_days' => (int) env('SEARCH_LOG_RETENTION_DAYS', 365),
];
