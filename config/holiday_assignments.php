<?php

return [
    'reminders_enabled' => env('HOLIDAY_ASSIGNMENT_REMINDERS_ENABLED', true),
    'reminder_hours' => (int) env('HOLIDAY_ASSIGNMENT_REMINDER_HOURS', 12),
];