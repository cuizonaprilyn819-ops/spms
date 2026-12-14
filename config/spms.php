<?php

$model = trim((string) env('OPENAI_MODEL')) ?: 'gpt-5.2';

return [
    'mov' => [
        'connection' => env('SPMS_MOV_CONNECTION', 'mov-processing'),
        'ocr_binary' => env('SPMS_MOV_OCR_BINARY'),
    ],
    'target_assistance' => ['enabled' => env('SPMS_TARGET_ASSISTANCE_ENABLED', true)],
    'ai' => [
        'enabled' => env('SPMS_AI_ENABLED', false),
        'api_key' => env('OPENAI_API_KEY'),
        'model' => $model,
        'document_model' => trim((string) env('OPENAI_DOCUMENT_MODEL')) ?: $model,
        'statement_template' => env('SPMS_REPORT_STATEMENT_TEMPLATE'),
    ],
    'email_notifications' => env('SPMS_EMAIL_NOTIFICATIONS', false),
    'pcr' => [
        'email_reminders' => env('SPMS_PCR_EMAIL_REMINDERS', true),
        'reminder_time' => env('SPMS_PCR_REMINDER_TIME', '08:00'),
    ],
];
