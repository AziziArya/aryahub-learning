<?php
// Copy this file to config/config.php and fill it in. config.php is NEVER committed and must NEVER be inside public_html.
// Placeholders containing CHANGE_ME are rejected in production, so an unedited copy cannot go live by accident.
return [
    'env'     => 'production',               // 'production' on the live site
    'app_url' => 'https://aryahub.ir',       // scheme + host, no trailing path
    'db' => [
        'host' => 'localhost',               // cPanel MariaDB is normally 'localhost'
        'name' => 'cpaneluser_learning',     // a NEW dedicated database (cPanel > MySQL Databases). Never aryahubi_comments.
        'user' => 'cpaneluser_learning',     // the user you attached to that database with ALL PRIVILEGES
        'pass' => 'CHANGE_ME',
    ],
    // 32+ random characters. Used for CSRF signatures and to hash IP addresses for rate limiting.
    // Generate one: https://www.random.org/strings/ or `php -r "echo bin2hex(random_bytes(32));"`
    'app_secret' => 'CHANGE_ME_64_hex_characters',
    // Enables the /setup page (migrations without SSH). 24+ random characters. Set to '' to disable once installed.
    'setup_token' => 'CHANGE_ME_long_random_token',
    // Registration requires this invite code (give it to your class). Empty string = open registration (not recommended).
    'registration_invite_code' => 'CHANGE_ME_class_invite_code',
    'default_group_name'       => 'Pilot Class',
    'max_recognized_devices'  => 2,          // further new devices are flagged for review, not blocked
    'session_idle_days' => 14, 'session_max_days' => 60,
    // Password hashing: Argon2id 19 MiB / 2 passes is the OWASP minimum and fits a 1 GB shared host.
    'password' => ['algo' => 'argon2id', 'memory_kib' => 19456, 'time_cost' => 2],
    // E-mailed password-reset links. Off by default: the administrator sets a temporary password instead (admin > users).
    'password_reset_email' => false,
    // Used only when the line above is true. 'mail' = PHP mail() through cPanel's mail server (set SPF/DKIM for your domain); 'log' = write nothing (dev only).
    'mail' => ['driver' => 'mail', 'from_address' => 'no-reply@aryahub.ir', 'from_name' => 'AryaHub Learning'],
    'rate_limit_enabled'   => true,
    'trusted_proxy_header' => null,          // e.g. 'CF-Connecting-IP' only if you really sit behind Cloudflare
];
