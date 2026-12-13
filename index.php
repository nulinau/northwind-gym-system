<?php
/**
 * Entry point: http://localhost/gym_system/
 * Sends you to the dashboard if logged in, otherwise to the login page.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

redirect(is_logged_in() ? home_page() : 'login.php');
