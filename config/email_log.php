<?php

return [
    'disk' => env('EMAIL_LOG_DISK', env('EMAIL_LOG_ATTACHMENT_DISK', 'email_log_attachments')),
    //in KB: the most that is logged of an email's body and of its headers (longer values are cut off),
    //and the largest attachment that is stored (0 stores attachments of any size)
    'max_body_size' => (int) env('EMAIL_LOG_MAX_BODY_SIZE', 1024),
    'max_attachment_size' => (int) env('EMAIL_LOG_MAX_ATTACHMENT_SIZE', 10240),
    //the queue connection and queue for the package's background work (currently only deleting the
    //attachments of deleted emails); "sync" runs it immediately
    'queue_connection' => env('EMAIL_LOG_QUEUE_CONNECTION', 'sync'),
    'queue' => env('EMAIL_LOG_QUEUE', null),
    //the automatic cleanup (php artisan email-log:prune), off unless a limit is set: the largest size
    //of the log in MB (the oldest emails are deleted first), the number of days an email is kept,
    //and the time of the daily cleanup (HH:MM, in the app's timezone)
    'max_size_mb' => env('EMAIL_LOG_MAX_SIZE_MB'),
    'max_age_days' => env('EMAIL_LOG_MAX_AGE_DAYS'),
    'prune_time' => env('EMAIL_LOG_PRUNE_TIME', '00:00'),
    'access_middleware' => env('EMAIL_LOG_ACCESS_MIDDLEWARE',null),
    'access_middleware_api' => env('EMAIL_LOG_ACCESS_MIDDLEWARE_API',null),
    'routes_prefix' => env('EMAIL_LOG_ROUTES_PREFIX',''),
    'routes_prefix_api' => env('EMAIL_LOG_ROUTES_PREFIX_API',''),
    'routes_webhook_prefix' => env('EMAIL_LOG_ROUTES_WEBHOOK_PREFIX', env('EMAIL_LOG_ROUTES_PREFIX','')),
    'mailgun' => [
        'secret' => env('EMAIL_LOG_MAILGUN_WEBHOOK_SIGNING_KEY', env('MAILGUN_SECRET', null)),
        'filter_unknown_emails' => env('EMAIL_LOG_MAILGUN_FILTER_UNKNOWN_EMAILS', true),
        'max_age' => env('EMAIL_LOG_MAILGUN_WEBHOOK_MAX_AGE', 86400),
    ],
];
