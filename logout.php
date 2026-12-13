<?php
/**
 * Logs the current user (staff or member) out.
 * Only accepts POST with a valid CSRF token (the Logout button in the navbar),
 * so a malicious link or image cannot log you out.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (!is_post() || !verify_csrf()) {
    redirect(is_logged_in() ? home_page() : 'login.php');
}

logout_user();
set_flash('success', 'You have been logged out.');
redirect('login.php');
