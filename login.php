<?php
/**
 * Administrator login page.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

// Already logged in? Go straight to your home page.
if (is_logged_in()) {
    redirect(home_page());
}

$needsSetup = admin_count() === 0;   // database.sql creates the manager account, so this means it wasn't imported
$error      = null;
$username   = '';
$role       = 'member';

if (!$needsSetup && is_post()) {
    $username = post_string('username');
    $password = (string) ($_POST['password'] ?? '');
    $role     = post_string('role') === 'admin' ? 'admin' : 'member';

    if (!verify_csrf()) {
        $error = 'Your form expired. Please try again.';
    } elseif ($username === '' || $password === '') {
        $error = 'Please enter both username and password.';
    } elseif (strlen($username) > 50 || strlen($password) > 72) {
        $error = 'Invalid username or password.';
    } else {
        $error = attempt_login($role, $username, $password);
        if ($error === null) {
            set_flash('success', 'Welcome back, ' . $_SESSION['user_name'] . '!');
            redirect(home_page());
        }
    }
}

$pageTitle = 'Login';
$bodyClass = 'auth-split-page';
require __DIR__ . '/includes/header.php';
auth_layout_start('Welcome back 👋', ['Sign in to book classes and manage your membership.',
                                      'Sign in to manage members, classes and equipment.']);
?>
            <?= render_flashes() ?>

            <?php if ($needsSetup): ?>
                <div class="alert alert-warning mb-0">
                    <i class="bi bi-exclamation-triangle me-1"></i>
                    No staff accounts found. Import <strong>database.sql</strong> in phpMyAdmin: it creates the
                    manager account (username <strong>Asuka</strong>).
                </div>
            <?php else: ?>
                <?php if ($error): ?>
                    <div class="alert alert-danger"><i class="bi bi-x-circle me-1"></i><?= e($error) ?></div>
                <?php endif; ?>

                <form method="post" class="needs-validation" novalidate>
                    <?= csrf_field() ?>

                    <div class="btn-group w-100 mb-4" role="group" aria-label="Log in as">
                        <input type="radio" class="btn-check" name="role" id="role_member" value="member"
                               <?= $role === 'member' ? 'checked' : '' ?>>
                        <label class="btn btn-role btn-role-member py-2" for="role_member"><i class="bi bi-person me-1"></i>Member</label>
                        <input type="radio" class="btn-check" name="role" id="role_admin" value="admin"
                               <?= $role === 'admin' ? 'checked' : '' ?>>
                        <label class="btn btn-role btn-role-staff py-2" for="role_admin"><i class="bi bi-person-badge me-1"></i>Staff</label>
                    </div>

                    <div class="mb-3">
                        <label for="username" class="form-label">Username</label>
                        <div class="input-group has-validation">
                            <span class="input-group-text"><i class="bi bi-person"></i></span>
                            <input type="text" class="form-control" id="username" name="username"
                                   value="<?= e($username) ?>" maxlength="50" autocomplete="username"
                                   required autofocus>
                            <div class="invalid-feedback">Please enter your username.</div>
                        </div>
                    </div>

                    <div class="mb-4">
                        <div class="d-flex justify-content-between">
                            <label for="password" class="form-label">Password</label>
                            <a href="<?= e(url('forgot_password.php')) ?>" class="small">Forgot password?</a>
                        </div>
                        <div class="input-group has-validation">
                            <span class="input-group-text"><i class="bi bi-lock"></i></span>
                            <input type="password" class="form-control" id="password" name="password"
                                   maxlength="72" autocomplete="current-password" required>
                            <button class="btn btn-outline-secondary" type="button"
                                    data-toggle-password="#password" aria-label="Show password">
                                <i class="bi bi-eye"></i>
                            </button>
                            <div class="invalid-feedback">Please enter your password.</div>
                        </div>
                    </div>

                    <!-- Colour and text follow the Member / Staff switch (CSS :has, see style.css) -->
                    <button type="submit" class="btn btn-member btn-login btn-lg w-100">
                        <span class="when-member">Log in as Member</span><span class="when-staff">Log in as Staff</span>
                        <i class="bi bi-arrow-right ms-1"></i>
                    </button>
                </form>

                <p class="text-center mt-4 mb-0">
                    <span class="when-member">New here? <a href="<?= e(url('register.php')) ?>" class="fw-semibold">Create a member account</a></span>
                    <!-- Staff can't sign themselves up: the manager adds them (Staff page) -->
                    <span class="when-staff text-muted"><i class="bi bi-info-circle me-1"></i>New staff? Ask the manager to create your account.</span>
                </p>
            <?php endif; ?>
<?php auth_layout_end(); ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
