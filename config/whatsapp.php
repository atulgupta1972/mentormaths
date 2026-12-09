<?php

return [
    /*
    | Drivers: manual (copy/open wa.me only), log (write to laravel.log), meta (Cloud API).
    | Legacy env PROGRESS_SUMMARY_WHATSAPP_DRIVER is still read as fallback.
    */
    'driver' => env('WHATSAPP_DRIVER', env('PROGRESS_SUMMARY_WHATSAPP_DRIVER', 'manual')),

    'enabled' => env('WHATSAPP_ENABLED', false),

    'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '91'),

    'channels' => [
        'access_code' => env('WHATSAPP_CHANNEL_ACCESS_CODE', true),
        'progress_summary' => env('WHATSAPP_PROGRESS_SUMMARY', true),
        'daily_balance' => env('WHATSAPP_DAILY_BALANCE', true),
        'assignment_assigned' => env('WHATSAPP_ASSIGNMENT_ASSIGNED', true),
        'assignment_completed' => env('WHATSAPP_ASSIGNMENT_COMPLETED', true),
        'pending_work' => env('WHATSAPP_PENDING_WORK', true),
        'study_plan_status' => env('WHATSAPP_STUDY_PLAN_STATUS', true),
        'inbox_reply' => env('WHATSAPP_INBOX_REPLY', true),
    ],

    'schedule' => [
        'weekly_summary_enabled' => env('WHATSAPP_WEEKLY_SUMMARY_ENABLED', true),
        'weekly_summary_day' => (int) env('WHATSAPP_WEEKLY_SUMMARY_DAY', 6),
        'weekly_summary_time' => env('WHATSAPP_WEEKLY_SUMMARY_TIME', '08:00'),
        'daily_balance_enabled' => env('WHATSAPP_DAILY_BALANCE_ENABLED', true),
        'daily_balance_time' => env('WHATSAPP_DAILY_BALANCE_TIME', env('DAILY_BALANCE_EMAIL_TIME', '14:00')),
        'study_plan_status_enabled' => env('WHATSAPP_STUDY_PLAN_STATUS_ENABLED', true),
        'study_plan_status_day' => (int) env('WHATSAPP_STUDY_PLAN_STATUS_DAY', 6),
        'study_plan_status_time' => env('WHATSAPP_STUDY_PLAN_STATUS_TIME', '08:30'),
    ],

    'templates' => [
        'enabled' => env('WHATSAPP_TEMPLATES_ENABLED', true),
        'default_name' => env('WHATSAPP_TEMPLATE_NAME', 'mentor_maths_update'),
        'language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'en'),
        'body_max_length' => 900,
        // Utility template whose body already contains the paragraph breaks.
        // Each of the 10 variables is one line. See mentor_maths_progress.
        'progress_report_name' => env('WHATSAPP_TEMPLATE_PROGRESS_REPORT', 'mentor_maths_progress'),
        // Test/practice completion — 6 body variables; line breaks live in the template.
        'completion_name' => env('WHATSAPP_TEMPLATE_ASSIGNMENT_COMPLETED', 'mentor_maths_completed'),
        // Study plan performance — DOCUMENT header + 6 body variables (approve in Meta Business Manager).
        'study_plan_name' => env('WHATSAPP_TEMPLATE_STUDY_PLAN_STATUS', 'mentor_maths_study_plan'),
        'names' => [
            'progress_summary' => env('WHATSAPP_TEMPLATE_PROGRESS_SUMMARY', env('WHATSAPP_TEMPLATE_NAME', 'mentor_maths_update')),
            'daily_balance' => env('WHATSAPP_TEMPLATE_DAILY_BALANCE', env('WHATSAPP_TEMPLATE_NAME', 'mentor_maths_update')),
            'assignment_assigned' => env('WHATSAPP_TEMPLATE_ASSIGNMENT', env('WHATSAPP_TEMPLATE_NAME', 'mentor_maths_update')),
            // Do not fall back to mentor_maths_work / assignment template — that flattens the score report.
            'assignment_completed' => env('WHATSAPP_TEMPLATE_ASSIGNMENT_COMPLETED', 'mentor_maths_completed'),
            'pending_work' => env('WHATSAPP_TEMPLATE_PENDING_WORK', env('WHATSAPP_TEMPLATE_NAME', 'mentor_maths_update')),
            'study_plan_status' => env('WHATSAPP_TEMPLATE_STUDY_PLAN_STATUS', 'mentor_maths_study_plan'),
        ],
    ],

    'meta' => [
        'api_version' => env('WHATSAPP_META_API_VERSION', 'v21.0'),
        'phone_number_id' => env('WHATSAPP_META_PHONE_NUMBER_ID'),
        'access_token' => env('WHATSAPP_META_ACCESS_TOKEN'),
        'business_account_id' => env('WHATSAPP_META_BUSINESS_ACCOUNT_ID'),
        'app_secret' => env('WHATSAPP_META_APP_SECRET'),
    ],

    'webhook' => [
        'verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
    ],

    'log_messages' => env('WHATSAPP_LOG_MESSAGES', true),

    'log_to_database' => env('WHATSAPP_LOG_TO_DATABASE', true),

    'max_message_length' => 4000,
];
