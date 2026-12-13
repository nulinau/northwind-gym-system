<?php
/**
 * Public page: a new member creates their own account.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

if (is_logged_in()) {
    redirect(home_page());
}

$fields = ['full_name', 'username', 'email', 'phone', 'gender', 'date_of_birth',
           'address', 'emergency_contact_name', 'emergency_contact_phone'];
$m      = array_fill_keys($fields, '');
$errors = [];

if (is_post()) {
    $m        = member_input($fields);
    $password = (string) ($_POST['password'] ?? '');

    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    } else {
        $errors = validate_member($m);
        if ($passwordError = password_error($password, (string) ($_POST['password_confirm'] ?? ''))) {
            $errors[] = $passwordError;
        }
    }

    if (!$errors) {
        $result = create_member($m, $password);
        if (is_int($result)) {
            set_flash('success', 'Account created! You can now log in as a member.');
            redirect('login.php');
        }
        $errors[] = $result;
    }
}

$pageTitle = 'Member Registration';
$bodyClass = 'auth-split-page';
require __DIR__ . '/includes/header.php';
auth_layout_start('Join the gym 💪', 'Create your member account. It only takes a minute.', true);
?>

            <?php if ($errors): ?>
                <div class="alert alert-danger">
                    <ul class="mb-0 ps-3">
                        <?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="post" class="needs-validation" novalidate>
                <?= csrf_field() ?>
                <div class="row g-3 mb-3">
                    <div class="col-12"><?= member_field('full_name', $m) ?></div>
                    <div class="col-md-6"><?= member_field('username', $m) ?></div>
                    <div class="col-md-6"><?= member_field('email', $m) ?></div>
                    <div class="col-md-6"><?= member_field('phone', $m) ?></div>
                    <div class="col-md-6"><?= member_field('gender', $m) ?></div>
                    <div class="col-md-6"><?= member_field('date_of_birth', $m) ?></div>
                    <div class="col-12"><?= member_field('address', $m) ?></div>
                    <div class="col-md-6"><?= member_field('emergency_contact_name', $m) ?></div>
                    <div class="col-md-6"><?= member_field('emergency_contact_phone', $m) ?></div>
                </div>
                <div class="mb-4"><?= password_fields() ?></div>

                <button type="submit" class="btn btn-member btn-lg w-100">
                    Create Account <i class="bi bi-arrow-right ms-1"></i>
                </button>
            </form>

            <p class="text-center mt-4 mb-0">
                Already a member? <a href="<?= e(url('login.php')) ?>" class="fw-semibold">Log in</a>
            </p>
<?php auth_layout_end(); ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
