<?php
/**
 * Forgot password.
 * The user enters their username AND email; if both belong to the same account we email
 * a one-time reset link (valid 30 minutes). The page always shows the same
 * message, so it cannot be used to discover which usernames or emails are registered.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (is_logged_in()) {
    redirect(home_page());
}

$error    = null;
$sent     = false;
$devLinks = [];   // shown on screen only on localhost in debug mode (XAMPP has no mail server)
$email    = '';
$username = '';

if (is_post()) {
    $email    = post_string('email');
    $username = post_string('username');

    if (!verify_csrf()) {
        $error = 'Your form expired. Please try again.';
    } elseif ($username === '' || mb_strlen($username) > 50) {
        $error = 'Please enter your username.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
        $error = 'Please enter a valid email address.';
    } else {
        $sent    = true;
        $pdo     = db();
        $isLocal = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);

        // Staff and members are separate tables - check both for an account with this username + email.
        foreach (ACCOUNT_TABLES as $role => ['table' => $table, 'active' => $active]) {
            // Skip if a link was issued in the last minute (stops email flooding).
            $stmt = $pdo->prepare(
                "SELECT id, username, full_name FROM $table
                  WHERE username = ? AND email = ? AND $active
                    AND (reset_expires IS NULL OR reset_expires < DATE_ADD(NOW(), INTERVAL 29 MINUTE))
                  LIMIT 1"
            );
            $stmt->execute([$username, $email]);
            $account = $stmt->fetch();
            if (!$account) {
                continue;
            }

            $token = bin2hex(random_bytes(32));
            $pdo->prepare("UPDATE $table
                              SET reset_token_hash = ?, reset_expires = DATE_ADD(NOW(), INTERVAL 30 MINUTE)
                            WHERE id = ?")
                ->execute([hash('sha256', $token), $account['id']]);

            $link  = SITE_ORIGIN . url('reset_password.php?token=' . $token);
            $label = $role === 'admin' ? 'staff' : 'member';

            $body = "Hello {$account['full_name']},\n\n"
                  . "Your {$label} username is: {$account['username']}\n\n"
                  . "To set a new password, open this link within 30 minutes:\n{$link}\n\n"
                  . "If you did not ask for this, you can ignore this email.";
            // Same message as HTML (inline styles: email apps ignore <style> sheets)
            $html = '<div style="background:#eef4f9;padding:24px 12px;font-family:Segoe UI,Arial,sans-serif">'
                  . '<div style="max-width:480px;margin:0 auto;background:#fff;border-radius:14px;overflow:hidden">'
                  . '<div style="background:#0b1628;padding:20px 24px;color:#bae6fd;font-size:20px;font-weight:700;letter-spacing:1px">'
                  . '💪 ' . e(strtoupper(APP_NAME)) . '</div>'
                  . '<div style="padding:24px;color:#1f2937;font-size:15px;line-height:1.5">'
                  . '<p style="margin:0 0 12px">Hello ' . e($account['full_name']) . ',</p>'
                  . '<p style="margin:0 0 12px">Your ' . e($label) . ' username is: <strong>' . e($account['username']) . '</strong></p>'
                  . '<p style="margin:0 0 20px">To set a new password, click the button within 30 minutes:</p>'
                  . '<p style="margin:0 0 20px"><a href="' . e($link) . '" style="background:#0369a1;color:#fff;text-decoration:none;'
                  . 'padding:12px 22px;border-radius:999px;font-weight:600;display:inline-block">Reset my password</a></p>'
                  . '<p style="margin:0;color:#6b7280;font-size:13px">If you did not ask for this, you can ignore this email.</p>'
                  . '</div></div></div>';
            $mailed = send_mail($email, APP_NAME . ' - account recovery', $body, $html);

            if (!$mailed && APP_DEBUG && $isLocal) {
                $devLinks[] = ['role' => $label, 'username' => $account['username'], 'link' => $link];
            }
        }
    }
}

$pageTitle = 'Forgot Password';
$bodyClass = 'auth-split-page';
require __DIR__ . '/includes/header.php';
auth_layout_start('Forgot your password?', "Enter your username and email and we'll send you a reset link.");
?>

            <?php if ($sent): ?>
                <div class="alert alert-success">
                    <i class="bi bi-envelope-check me-1"></i>
                    If that username and email match an account, a reset link has been sent to the email.
                </div>
                <?php foreach ($devLinks as $devLink): ?>
                    <div class="alert alert-warning small">
                        <strong>Dev mode:</strong> email <?= mail_is_configured() ? 'could not be sent (see the PHP error log)' : 'is not set up (SMTP settings in config.php)' ?>.<br>
                        <?= e(ucfirst($devLink['role'])) ?> username: <strong><?= e($devLink['username']) ?></strong><br>
                        <a href="<?= e($devLink['link']) ?>">Open reset link</a>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <?php if ($error): ?>
                    <div class="alert alert-danger"><i class="bi bi-x-circle me-1"></i><?= e($error) ?></div>
                <?php endif; ?>

                <form method="post" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label for="username" class="form-label">Username</label>
                        <div class="input-group has-validation">
                            <span class="input-group-text"><i class="bi bi-person"></i></span>
                            <input type="text" class="form-control" id="username" name="username"
                                   value="<?= e($username) ?>" maxlength="50" autocomplete="username" required autofocus>
                            <div class="invalid-feedback">Please enter your username.</div>
                        </div>
                    </div>
                    <div class="mb-4">
                        <label for="email" class="form-label">Email address</label>
                        <div class="input-group has-validation">
                            <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                            <input type="email" class="form-control" id="email" name="email"
                                   value="<?= e($email) ?>" maxlength="100" autocomplete="email" required>
                            <div class="invalid-feedback">Please enter a valid email.</div>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-member btn-lg w-100">
                        <i class="bi bi-send me-1"></i>Send Recovery Email
                    </button>
                </form>
            <?php endif; ?>

            <div class="text-center mt-4">
                <a href="<?= e(url('login.php')) ?>"><i class="bi bi-arrow-left me-1"></i>Back to login</a>
            </div>
<?php auth_layout_end(); ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
