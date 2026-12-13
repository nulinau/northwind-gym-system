<?php
/**
 * Set a new password using the one-time link from forgot_password.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (is_logged_in()) {
    redirect(home_page());
}

$token = is_string($_GET['token'] ?? null) ? $_GET['token'] : '';
$account = find_account_by_reset_token($token);   // staff or member account
$error = null;

if ($account && is_post()) {
    $password = (string) ($_POST['password'] ?? '');
    $confirm  = (string) ($_POST['password_confirm'] ?? '');

    if (!verify_csrf()) {
        $error = 'Your form expired. Please try again.';
    } elseif (!($error = password_error($password, $confirm))) {
        // Token is single-use; also clear any lockout from forgotten-password attempts.
        // $account['table'] comes from ACCOUNT_TABLES (admins/members), not from the user.
        db()->prepare("UPDATE {$account['table']}
                          SET password_hash = ?, reset_token_hash = NULL, reset_expires = NULL,
                              failed_attempts = 0, locked_until = NULL
                        WHERE id = ?")
            ->execute([password_hash($password, PASSWORD_DEFAULT), $account['id']]);

        set_flash('success', 'Password updated. You can now log in.');
        redirect('login.php');
    }
}

$pageTitle = 'Reset Password';
$bodyClass = 'auth-split-page';
require __DIR__ . '/includes/header.php';
auth_layout_start('Set a new password', $account ? 'Username: ' . $account['username'] : 'Choose a strong password you don\'t use anywhere else.');
?>

            <?php if (!$account): ?>
                <div class="alert alert-danger">
                    <i class="bi bi-x-circle me-1"></i>This reset link is invalid or has expired.
                </div>
                <a href="<?= e(url('forgot_password.php')) ?>" class="btn btn-member btn-lg w-100">Request a New Link</a>
            <?php else: ?>
                <?php if ($error): ?>
                    <div class="alert alert-danger"><i class="bi bi-x-circle me-1"></i><?= e($error) ?></div>
                <?php endif; ?>

                <form method="post" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label for="password" class="form-label">New password</label>
                        <div class="input-group has-validation">
                            <input type="password" class="form-control" id="password" name="password"
                                   minlength="8" maxlength="72" autocomplete="new-password" required autofocus>
                            <button class="btn btn-outline-secondary" type="button"
                                    data-toggle-password="#password" aria-label="Show password">
                                <i class="bi bi-eye"></i>
                            </button>
                            <div class="invalid-feedback">At least 8 characters.</div>
                        </div>
                        <div class="form-text">At least 8 characters, including a letter and a number.</div>
                    </div>

                    <div class="mb-4">
                        <label for="password_confirm" class="form-label">Confirm new password</label>
                        <input type="password" class="form-control" id="password_confirm" name="password_confirm"
                               data-match="#password" maxlength="72" autocomplete="new-password" required>
                        <div class="invalid-feedback">Passwords must match.</div>
                    </div>

                    <button type="submit" class="btn btn-member btn-lg w-100">
                        <i class="bi bi-check2-circle me-1"></i>Save New Password
                    </button>
                </form>
            <?php endif; ?>

            <div class="text-center mt-4">
                <a href="<?= e(url('login.php')) ?>"><i class="bi bi-arrow-left me-1"></i>Back to login</a>
            </div>
<?php auth_layout_end(); ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
