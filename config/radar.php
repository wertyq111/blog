<?php

return [
    'service_url' => env('RADAR_SERVICE_URL', 'http://10.10.9.113:3090'),
    'service_token' => env('RADAR_SERVICE_TOKEN', ''),
    'admin_token' => env('RADAR_ADMIN_TOKEN', ''),
    'sync_token' => env('RADAR_SYNC_TOKEN', ''),
    'timeout' => (int) env('RADAR_TIMEOUT', 15),
    'parse_timeout' => (int) env('RADAR_PARSE_TIMEOUT', 45),
    'report_timeout' => (int) env('RADAR_REPORT_TIMEOUT', 60),
    'fixed_ai_model' => env('RADAR_FIXED_AI_MODEL', 'deepseek-ai/DeepSeek-V4.1-Flash'),
    'default_new_task_visibility' => env('RADAR_DEFAULT_NEW_TASK_VISIBILITY', 'private'),
];
