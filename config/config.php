<?php
/**
 * Application settings.
 * Change these values to match your own XAMPP setup.
 */
declare(strict_types=1);

// ---- General ----
define('APP_NAME', 'NorthWind Gym');
define('BASE_URL', getenv('BASE_URL') !== false ? rtrim((string)getenv('BASE_URL'), '/') : '');  // '' = site root when hosted
define('SITE_ORIGIN', getenv('SITE_ORIGIN') ?: (isset($_SERVER['HTTP_HOST']) ? 'https://' . $_SERVER['HTTP_HOST'] : 'http://localhost'));  // used in emailed links; change to your real domain when hosted
define('APP_DEBUG', getenv('APP_DEBUG') === '1');                  // set to false when the project is finished

// Change to your own timezone, e.g. 'Asia/Kuala_Lumpur', 'Asia/Singapore', 'Europe/London'.
// Membership expiry and maintenance due dates depend on this.
date_default_timezone_set('Asia/Kuala_Lumpur');

// ---- Database (MariaDB running inside the same container) ----
define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
define('DB_PORT', (int)(getenv('DB_PORT') ?: 3306));
define('DB_NAME', getenv('DB_NAME') ?: 'gym_db');
define('DB_USER', getenv('DB_USER') ?: 'gym');
define('DB_PASS', getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : 'gym');

// ---- Email (password recovery) ----
// Leave SMTP_USER empty to skip email: on localhost in debug mode the reset link is shown on screen instead.
// Gmail: turn on 2-Step Verification, then Google Account > Security > App passwords, and paste the
// 16-letter code below (NOT your normal Gmail password). Never share or upload this file once filled in.
define('SMTP_HOST', 'smtp.gmail.com');
define('SMTP_PORT', 587);
define('SMTP_SECURE', 'tls');               // 'tls' (port 587), 'ssl' (port 465), or '' for a local test server
define('SMTP_USER', getenv('SMTP_USER') ?: '');
define('SMTP_PASS', getenv('SMTP_PASS') ?: '');    // the 16-letter app password
define('MAIL_FROM_NAME', APP_NAME);

// ---- Security ----
define('MAX_LOGIN_ATTEMPTS', 5);            // wrong passwords before the account is locked
define('LOCKOUT_MINUTES', 15);              // how long the lock lasts
define('SESSION_TIMEOUT_MINUTES', 30);      // auto-logout after this much inactivity

