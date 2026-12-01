<?php

/*
| Account lockout, IP blocking and security notifications for sign-in.
| See docs/auth-security.md. Every value can be overridden in .env.
| Lists are comma separated; "lockout_steps" is "failed attempt:minutes".
*/

return [

    // Failed attempt number => lockout minutes. Attempts beyond the last step use the last step. Capped by max_lockout_minutes.
    'lockout_steps' => env('AUTH_LOCKOUT_STEPS', '4:15,5:30,6:60,7:120,8:240,9:480,10:1440'),

    'max_lockout_minutes' => (int) env('AUTH_MAX_LOCKOUT_MINUTES', 1440),

    // Failed attempt history expires this long after the last counted failure (never before a lockout ends).
    'history_ttl_hours' => (int) env('AUTH_ATTEMPT_HISTORY_HOURS', 48),

    // Attempt numbers at which the account owner / the administrators are notified.
    'user_notify_at' => env('AUTH_USER_NOTIFY_AT', '3,5,8,10'),
    'admin_notify_at' => env('AUTH_ADMIN_NOTIFY_AT', '5,8,10'),

    // Beyond the highest threshold, a new notification is sent at most this often.
    'user_notify_cooldown_minutes' => (int) env('AUTH_USER_NOTIFY_COOLDOWN', 2880),
    'admin_notify_cooldown_minutes' => (int) env('AUTH_ADMIN_NOTIFY_COOLDOWN', 2880),

    'ip' => [
        // The IP address that makes the Nth consecutive failed attempt on one account is blocked for good.
        'permanent_block_at_attempt' => (int) env('AUTH_IP_PERMANENT_BLOCK_AT', 10),

        // Independent IP tracking: failures and distinct targeted accounts (known or not) from one address.
        'window_minutes' => (int) env('AUTH_IP_WINDOW_MINUTES', 60),
        'max_failed_attempts' => (int) env('AUTH_IP_MAX_FAILED', 30),
        'max_distinct_accounts' => (int) env('AUTH_IP_MAX_ACCOUNTS', 8),
        'auto_block_minutes' => (int) env('AUTH_IP_AUTO_BLOCK_MINUTES', 1440),

        // Never blocked automatically or manually: loopback, private, link-local and carrier-grade NAT ranges
        // (a reverse proxy or internal host would lock out every visitor).
        'protected_ranges' => [
            '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '100.64.0.0/10', '0.0.0.0/8',
            '::1/128', 'fc00::/7', 'fe80::/10', '::/128',
        ],

        // Days an unblocked or expired IP block record is kept (active blocks are kept until removed).
        'history_retention_days' => (int) env('AUTH_IP_BLOCK_HISTORY_DAYS', 180),
    ],

    // Password reset requests per hour.
    'reset_requests' => [
        'per_email' => (int) env('AUTH_RESET_PER_EMAIL', 3),
        'per_ip' => (int) env('AUTH_RESET_PER_IP', 10),
    ],

    // Days a lifted or expired manual account block is kept as an administrative record.
    'block_history_retention_days' => (int) env('AUTH_BLOCK_HISTORY_DAYS', 365),

    // Reset links are built from APP_URL, never from the request's Host header.
    'reset_url_from_app_url' => (bool) env('AUTH_RESET_URL_FROM_APP_URL', true),
];
