<?php
/**
 * Staff page (FR_1.4): add a member (member_form.php) or edit their details (member_form.php?id=5).
 * Uses the same fields and checks as register.php / profile.php (includes/members.php).
 * Staff set a temporary password only when adding; they never see or change an existing password
 * (members change it on My Profile or use Forgot Password).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id     = isset($_GET['id']) ? (int) $_GET['id'] : null;
$fields = ['full_name', 'username', 'email', 'phone', 'gender', 'date_of_birth',
           'address', 'emergency_contact_name', 'emergency_contact_phone'];
if ($id !== null) {
    $fields = array_values(array_diff($fields, ['username']));   // the login name stays as the member chose it
}
$m      = array_fill_keys($fields, '');
$errors = [];

if ($id !== null) {
    $stmt = db()->prepare('SELECT * FROM members WHERE id = ?');
    $stmt->execute([$id]);
    $m = $stmt->fetch();
    if (!$m) {
        set_flash('danger', 'Member not found.');
        redirect('members.php');
    }
}

if (is_post()) {
    $input = member_input($fields);
    $m     = array_merge($m, $input);           // re-show what was typed

    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    } else {
        $errors = validate_member($input, $id);
        if ($id === null && ($passwordError = password_error((string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirm'] ?? '')))) {
            $errors[] = $passwordError;
        }
    }

    if (!$errors) {
        $result = $id === null ? create_member($input, (string) $_POST['password']) : update_member($id, $input);
        if (is_int($result) || $result === null) {
            $id ??= $result;
            set_flash('success', is_int($result)
                ? 'Member added. Give them their username and temporary password; they can change it on My Profile.'
                : 'Member details saved.');
            redirect('member_view.php?id=' . $id);
        }
        $errors[] = $result;
    }
}

$pageTitle = $id === null ? 'Add Member' : 'Edit Member';
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('members.php')) ?>">Members</a></li>
        <?php if ($id !== null): ?>
            <li class="breadcrumb-item"><a href="<?= e(url('member_view.php?id=' . $id)) ?>"><?= e($m['member_code']) ?></a></li>
        <?php endif; ?>
        <li class="breadcrumb-item active" aria-current="page"><?= e($pageTitle) ?></li>
    </ol>
</nav>
<h1 class="h3 mb-3"><?= e($pageTitle) ?></h1>

<?php if ($errors): ?>
    <div class="alert alert-danger">
        <ul class="mb-0 ps-3"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<form method="post" class="needs-validation card border-0 shadow-sm" style="max-width: 820px" novalidate>
    <div class="card-body">
        <?= csrf_field() ?>
        <h2 class="h6 text-muted mb-3">Personal details</h2>
        <div class="row g-3 mb-4">
            <div class="col-md-6"><?= member_field('full_name', $m) ?></div>
            <div class="col-md-6">
                <?php if ($id === null): ?>
                    <?= member_field('username', $m) ?>
                <?php else: ?>
                    <label class="form-label">Username</label>
                    <input type="text" class="form-control" value="<?= e($m['username']) ?>" disabled>
                    <div class="form-text">The member's login name can't be changed.</div>
                <?php endif; ?>
            </div>
            <div class="col-md-6"><?= member_field('email', $m) ?></div>
            <div class="col-md-6"><?= member_field('phone', $m) ?></div>
            <div class="col-md-6"><?= member_field('gender', $m) ?></div>
            <div class="col-md-6"><?= member_field('date_of_birth', $m) ?></div>
            <div class="col-12"><?= member_field('address', $m) ?></div>
        </div>

        <h2 class="h6 text-muted mb-3"><i class="bi bi-heart-pulse me-1"></i>Emergency contact</h2>
        <div class="row g-3 mb-2">
            <div class="col-md-6"><?= member_field('emergency_contact_name', $m) ?></div>
            <div class="col-md-6"><?= member_field('emergency_contact_phone', $m) ?></div>
        </div>

        <?php if ($id === null): ?>
            <h2 class="h6 text-muted mt-4 mb-3"><i class="bi bi-key me-1"></i>Temporary password</h2>
            <?= password_fields('Temporary password') ?>
            <div class="form-text mt-2">Tell the member their username and this password. They can change it on My Profile.</div>
        <?php else: ?>
            <p class="small text-muted mt-3 mb-0"><i class="bi bi-shield-lock me-1"></i>Passwords can't be seen or changed by staff.
                A member who forgot theirs can use "Forgot password" on the login page.</p>
        <?php endif; ?>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i><?= $id === null ? 'Add Member' : 'Save Changes' ?></button>
        <a href="<?= e(url($id === null ? 'members.php' : 'member_view.php?id=' . $id)) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
