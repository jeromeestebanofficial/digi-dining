<?php

return [
    /*
     * Only admins with this email domain suffix may log in to the platform.
     * Can be overridden via PLATFORM_ADMIN_EMAIL_DOMAIN in .env.
     */
    'admin_email_domain' => env('PLATFORM_ADMIN_EMAIL_DOMAIN', '@digidining.com'),

    /*
     * Maximum failed login attempts before an admin account is temporarily locked.
     */
    'login_max_attempts' => (int) env('PLATFORM_LOGIN_MAX_ATTEMPTS', 5),

    /*
     * Duration in minutes for the account lockout after max attempts are exceeded.
     */
    'login_lockout_minutes' => (int) env('PLATFORM_LOGIN_LOCKOUT_MINUTES', 15),
];
