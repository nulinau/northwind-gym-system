<?php
/**
 * Staff page: everyone sees the staff list and can change their own password.
 * Only the MANAGER can add staff (staff_form.php) and deactivate / re-activate them.
 * Accounts are never deleted, and the manager account can't be deactivated.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin     = require_login();
$isManager = $admin['role'] === 'manager';
$errors    = [];

if (is_post()) {
    $action = post_string('action');

    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
        redirect('staff.php');
    }

    if ($action === 'status') {
        require_manager('staff.php');
        $staffId = (int) ($_POST['staff_id'] ?? 0);
        $active  = post_string('new_status') === 'active' ? 1 : 0;
        // role = 'staff' in the WHERE: the manager account itself can never be deactivated.
        $stmt = db()->prepare("UPDATE admins SET is_active = ? WHERE id = ? AND role = 'staff'");
        $stmt->execute([$active, $staffId]);
        if ($stmt->rowCount()) {
            set_flash('success', $active ? 'Staff account re-activated.' : 'Staff account deactivated. They can no longer log in.');
        }
        redirect('staff.php');
    }

    if ($action === 'password') {
        $hash = db()->prepare('SELECT password_hash FROM admins WHERE id = ?');
        $hash->execute([$admin['id']]);
        if (!password_verify((string) ($_POST['current_password'] ?? ''), (string) $hash->fetchColumn())) {
            $errors[] = 'Your current password is incorrect.';
        } elseif ($passwordError = password_error((string) ($_POST['password'] ?? ''), (string) ($_POST['password_confirm'] ?? ''))) {
            $errors[] = $passwordError;
        } else {
            db()->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')
                ->execute([password_hash((string) $_POST['password'], PASSWORD_DEFAULT), $admin['id']]);
            set_flash('success', 'Your password has been changed.');
            redirect('staff.php');
        }
    }
}

$staff = db()->query("SELECT id, username, full_name, email, role, is_active, last_login_at, created_at
                        FROM admins ORDER BY role = 'manager' DESC, is_active DESC, full_name")->fetchAll();

$pageTitle = 'Staff';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <div>
        <h1 class="h3 mb-1">Staff</h1>
        <p class="text-muted mb-0">Everyone who can log in to the staff side.
            <?= $isManager ? '' : 'Only the manager can add or deactivate staff.' ?></p>
    </div>
    <?php if ($isManager): ?>
        <a href="<?= e(url('staff_form.php')) ?>" class="btn btn-primary"><i class="bi bi-person-plus me-1"></i>Add Staff</a>
    <?php endif; ?>
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr><th>Name</th><th>Role</th><th>Username</th><th>Email</th><th>Last login</th><th>Account</th>
                    <?php if ($isManager): ?><th class="text-end">Actions</th><?php endif; ?></tr>
            </thead>
            <tbody>
            <?php foreach ($staff as $s):
                $isMe = (int) $s['id'] === (int) $admin['id']; ?>
                <tr>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <?= trainer_avatar(['full_name' => $s['full_name']], 34) ?>
                            <span class="fw-semibold"><?= e($s['full_name']) ?></span>
                            <?php if ($isMe): ?><span class="badge text-bg-primary">You</span><?php endif; ?>
                        </div>
                    </td>
                    <td><span class="badge text-bg-<?= $s['role'] === 'manager' ? 'warning' : 'secondary' ?>"><?= $s['role'] === 'manager' ? 'Manager' : 'Staff' ?></span></td>
                    <td><?= e($s['username']) ?></td>
                    <td><?= e($s['email']) ?></td>
                    <td class="small text-nowrap"><?= $s['last_login_at'] ? e(date('j M Y, H:i', strtotime($s['last_login_at']))) : '<span class="text-muted">Never</span>' ?></td>
                    <td><span class="badge text-bg-<?= $s['is_active'] ? 'success' : 'secondary' ?>"><?= $s['is_active'] ? 'Active' : 'Deactivated' ?></span></td>
                    <?php if ($isManager): ?>
                    <td class="text-end text-nowrap">
                        <?php if ($s['role'] === 'staff'): ?>
                            <form method="post" class="d-inline"
                                  <?= $s['is_active'] ? 'onsubmit="return confirm(' . e(json_encode("Deactivate {$s['full_name']}? They will not be able to log in.")) . ')"' : '' ?>>
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="status">
                                <input type="hidden" name="staff_id" value="<?= (int) $s['id'] ?>">
                                <input type="hidden" name="new_status" value="<?= $s['is_active'] ? 'inactive' : 'active' ?>">
                                <?php if ($s['is_active']): ?>
                                    <button class="btn btn-sm btn-outline-danger"><i class="bi bi-person-x me-1"></i>Deactivate</button>
                                <?php else: ?>
                                    <button class="btn btn-sm btn-outline-success"><i class="bi bi-person-check me-1"></i>Activate</button>
                                <?php endif; ?>
                            </form>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="card border-0 shadow-sm" id="password" style="max-width: 720px">
    <div class="card-body">
        <h2 class="h5 mb-1"><i class="bi bi-lock me-1"></i>Change my password</h2>
        <p class="text-muted small">Just got a temporary password? Replace it here.</p>
        <?php if ($errors): ?>
            <div class="alert alert-danger"><ul class="mb-0 ps-3"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul></div>
        <?php endif; ?>
        <form method="post" class="needs-validation" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="password">
            <div class="mb-3" style="max-width: 340px">
                <label for="current_password" class="form-label">Current password</label>
                <input type="password" class="form-control" id="current_password" name="current_password"
                       maxlength="72" autocomplete="current-password" required>
                <div class="invalid-feedback">Please enter your current password.</div>
            </div>
            <?= password_fields('New password') ?>
            <button type="submit" class="btn btn-primary mt-3"><i class="bi bi-check2 me-1"></i>Change Password</button>
        </form>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
