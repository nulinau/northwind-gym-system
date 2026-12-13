<?php
/**
 * Manager only: add a staff account with a temporary password.
 * The new staff member logs in with it, then changes it on the Staff page ("Change my password").
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin  = require_manager('staff.php');
$s      = ['full_name' => '', 'username' => '', 'email' => ''];
$errors = [];

if (is_post()) {
    foreach (array_keys($s) as $field) {
        $s[$field] = post_string($field);
    }
    $errors = verify_csrf() ? [] : ['Your form expired. Please try again.'];
    // Same name / username / email rules as members; duplicates are checked against the admins table.
    $errors = [...$errors, ...validate_member($s, null, 'admins')];
    if ($passwordError = password_error((string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirm'] ?? ''))) {
        $errors[] = $passwordError;
    }

    if (!$errors) {
        try {
            db()->prepare('INSERT INTO admins (username, full_name, email, password_hash) VALUES (?, ?, ?, ?)')
                ->execute([$s['username'], $s['full_name'], $s['email'], password_hash((string) $_POST['password'], PASSWORD_DEFAULT)]);
            set_flash('success', "Staff account created for {$s['full_name']}. Give them the username and temporary password.");
            redirect('staff.php');
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '23000') {
                throw $ex;
            }
            $errors[] = 'That username or email was just taken. Please try another.';   // saved by someone a moment ago
        }
    }
}

$pageTitle = 'Add Staff';
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('staff.php')) ?>">Staff</a></li>
        <li class="breadcrumb-item active" aria-current="page">Add Staff</li>
    </ol>
</nav>
<h1 class="h3 mb-3">Add Staff</h1>

<?php if ($errors): ?>
    <div class="alert alert-danger"><ul class="mb-0 ps-3"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div>
<?php endif; ?>

<form method="post" class="needs-validation card border-0 shadow-sm" style="max-width: 720px" novalidate>
    <div class="card-body">
        <?= csrf_field() ?>
        <div class="row g-3 mb-3">
            <div class="col-12"><?= member_field('full_name', $s) ?></div>
            <div class="col-md-6"><?= member_field('username', $s) ?></div>
            <div class="col-md-6"><?= member_field('email', $s) ?></div>
        </div>
        <?= password_fields('Temporary password') ?>
        <div class="alert alert-info small mt-3 mb-0">
            <i class="bi bi-info-circle me-1"></i>Give the new staff member their username and temporary password.
            After logging in, they change it under <strong>Staff → Change my password</strong>.
            New staff can do everything except add or deactivate staff.
        </div>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="bi bi-person-plus me-1"></i>Create Staff Account</button>
        <a href="<?= e(url('staff.php')) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
