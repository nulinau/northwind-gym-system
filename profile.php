<?php
/**
 * Member page: view own profile, update contact details / emergency contact, change password.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$member = require_member();

$fields = ['full_name', 'gender', 'date_of_birth', 'email', 'phone', 'address',
           'emergency_contact_name', 'emergency_contact_phone'];
$m      = $member;
$errors = [];
$action = post_string('action');

if (is_post()) {
    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    } elseif ($action === 'details') {
        $input  = member_input($fields);
        $m      = array_merge($member, $input);       // re-show what they typed
        $errors = validate_member($input, (int) $member['id']);
        if (!$errors) {
            $error = update_member((int) $member['id'], $input);
            if ($error === null) {
                set_flash('success', 'Your details have been updated.');
                redirect('profile.php');
            }
            $errors[] = $error;
        }
    } elseif ($action === 'password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $hash    = db()->prepare('SELECT password_hash FROM members WHERE id = ?');
        $hash->execute([$member['id']]);

        if (!password_verify($current, (string) $hash->fetchColumn())) {
            $errors[] = 'Your current password is incorrect.';
        } elseif ($passwordError = password_error((string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirm'] ?? ''))) {
            $errors[] = $passwordError;
        } else {
            db()->prepare('UPDATE members SET password_hash = ? WHERE id = ?')
                ->execute([password_hash((string) $_POST['password'], PASSWORD_DEFAULT), $member['id']]);
            set_flash('success', 'Your password has been changed.');
            redirect('profile.php');
        }
    }
}

[$badgeText, $badgeColor] = membership_badge($member['membership_end']);

$pageTitle = 'My Profile';
require __DIR__ . '/includes/header.php';
?>
<h1 class="h3 mb-4">My Profile</h1>

<?php if ($errors): ?>
    <div class="alert alert-danger">
        <ul class="mb-0 ps-3"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <div class="text-center mb-3">
                    <div class="d-flex justify-content-center"><?= trainer_avatar(['full_name' => $member['full_name']], 72) ?></div>
                    <h2 class="h5 mt-2 mb-0"><?= e($member['full_name']) ?></h2>
                    <div class="text-muted small"><?= e($member['member_code']) ?> · @<?= e($member['username']) ?></div>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-5">Membership</dt>
                    <dd class="col-7"><span class="badge text-bg-<?= e($badgeColor) ?>"><?= e($badgeText) ?></span></dd>
                    <dt class="col-5">Plan</dt>
                    <dd class="col-7"><?= e($member['plan_name'] ?? '—') ?></dd>
                    <dt class="col-5">Start date</dt>
                    <dd class="col-7"><?= $member['membership_start'] ? e(date('j M Y', strtotime($member['membership_start']))) : '—' ?></dd>
                    <dt class="col-5">Valid until</dt>
                    <dd class="col-7 mb-0"><?= $member['membership_end'] ? e(date('j M Y', strtotime($member['membership_end']))) : '—' ?></dd>
                </dl>
                <a href="<?= e(url('member_plans.php')) ?>" class="btn btn-sm btn-outline-secondary w-100 mt-3">
                    <i class="bi bi-card-checklist me-1"></i>View membership plans
                </a>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-body">
                <h2 class="h5 mb-3"><i class="bi bi-person-lines-fill me-1"></i>My details</h2>
                <form method="post" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="details">
                    <div class="row g-3">
                        <div class="col-md-6"><?= member_field('full_name', $m) ?></div>
                        <div class="col-md-3"><?= member_field('gender', $m) ?></div>
                        <div class="col-md-3"><?= member_field('date_of_birth', $m) ?></div>
                        <div class="col-md-6"><?= member_field('email', $m) ?></div>
                        <div class="col-md-6"><?= member_field('phone', $m) ?></div>
                        <div class="col-12"><?= member_field('address', $m) ?></div>
                    </div>
                    <h3 class="h6 mt-4 mb-3"><i class="bi bi-heart-pulse me-1"></i>Emergency contact</h3>
                    <div class="row g-3">
                        <div class="col-md-6"><?= member_field('emergency_contact_name', $m) ?></div>
                        <div class="col-md-6"><?= member_field('emergency_contact_phone', $m) ?></div>
                    </div>
                    <button type="submit" class="btn btn-primary mt-4"><i class="bi bi-save me-1"></i>Save Details</button>
                </form>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <h2 class="h5 mb-3"><i class="bi bi-lock me-1"></i>Change password</h2>
                <form method="post" class="needs-validation" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="password">
                    <div class="mb-3">
                        <label for="current_password" class="form-label">Current password</label>
                        <input type="password" class="form-control" id="current_password" name="current_password"
                               maxlength="72" autocomplete="current-password" required>
                        <div class="invalid-feedback">Please enter your current password.</div>
                    </div>
                    <?= password_fields('New password') ?>
                    <button type="submit" class="btn btn-primary mt-4"><i class="bi bi-key me-1"></i>Change Password</button>
                </form>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
