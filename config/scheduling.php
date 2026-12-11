<?php

declare(strict_types=1);

return [

    'tasks' => [
        'time_entry_send_still_running_mails' => (bool) env('SCHEDULING_TASK_TIME_ENTRY_SEND_STILL_RUNNING_MAILS', true),
        'auth_send_mails_expiring_api_tokens' => (bool) env('SCHEDULING_TASK_AUTH_SEND_MAILS_EXPIRING_API_TOKENS', true),
        'self_hosting_check_for_update' => (bool) env('SCHEDULING_TASK_SELF_HOSTING_CHECK_FOR_UPDATE', true),
        'self_hosting_telemetry' => (bool) env('SCHEDULING_TASK_SELF_HOSTING_TELEMETRY', true),
        'import_prune' => (bool) env('SCHEDULING_TASK_IMPORT_PRUNE', true),
        'export_prune' => (bool) env('SCHEDULING_TASK_EXPORT_PRUNE', true),
        'utilization_send_digest' => (bool) env('SCHEDULING_TASK_UTILIZATION_SEND_DIGEST', true),
        'self_hosting_database_consistency' => (bool) env('SCHEDULING_TASK_SELF_HOSTING_DATABASE_CONSISTENCY', false),
        'timesheet_send_reminders' => (bool) env('SCHEDULING_TASK_TIMESHEET_SEND_REMINDERS', true),
    ],
];
