<?php
/**
 * Staff page: list membership plans, deactivate / re-activate them.
 * Plans are never deleted - members on a plan keep their dates even if it is deactivated.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

// ---- Deactivate / activate ----
if (is_post()) {
    $newStatus = post_string('new_status') === 'active' ? 'active' : 'inactive';

    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
    } else {
        $stmt = db()->prepare('UPDATE membership_plans SET status = ? WHERE id = ?');
        $stmt->execute([$newStatus, (int) ($_POST['plan_id'] ?? 0)]);
        if ($stmt->rowCount()) {
            set_flash('success', $newStatus === 'active'
                ? 'Plan re-activated.'
                : 'Plan deactivated. It can no longer be assigned; current members keep their dates.');
        }
    }
    redirect('plans.php');
}

$plans = db()->query(
    "SELECT p.*,
            (SELECT COUNT(*) FROM members m
              WHERE m.plan_id = p.id AND m.status = 'active' AND m.membership_end >= CURDATE()) AS current_members
       FROM membership_plans p
      ORDER BY p.status = 'inactive', p.duration_days, p.plan_name"
)->fetchAll();

$pageTitle = 'Membership Plans';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <h1 class="h3 mb-0">Membership Plans</h1>
    <a href="<?= e(url('plan_form.php')) ?>" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Add Plan</a>
</div>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Plan</th><th>Duration</th><th class="text-end">Price</th>
                    <th class="text-center">Current members</th><th>Status</th><th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$plans): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No plans yet. Click "Add Plan" to create one.</td></tr>
            <?php endif; ?>
            <?php foreach ($plans as $plan): $active = $plan['status'] === 'active'; ?>
                <tr class="<?= $active ? '' : 'text-muted' ?>">
                    <td>
                        <div class="fw-semibold"><?= e($plan['plan_name']) ?></div>
                        <?php if ($plan['description']): ?>
                            <div class="small text-muted"><?= e(mb_strimwidth($plan['description'], 0, 90, '…')) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="text-nowrap"><?= e(plan_duration_text((int) $plan['duration_days'])) ?></td>
                    <td class="text-end text-nowrap"><?= e(format_rm($plan['price'])) ?></td>
                    <td class="text-center"><?= (int) $plan['current_members'] ?></td>
                    <td><span class="badge text-bg-<?= $active ? 'success' : 'secondary' ?>"><?= $active ? 'Active' : 'Deactivated' ?></span></td>
                    <td class="text-end text-nowrap">
                        <a href="<?= e(url('plan_form.php?id=' . $plan['id'])) ?>" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-pencil me-1"></i>Edit
                        </a>
                        <form method="post" class="d-inline"
                              <?= $active ? 'onsubmit="return confirm(' . e(json_encode("Deactivate the {$plan['plan_name']} plan? It can no longer be assigned.")) . ')"' : '' ?>>
                            <?= csrf_field() ?>
                            <input type="hidden" name="plan_id" value="<?= (int) $plan['id'] ?>">
                            <input type="hidden" name="new_status" value="<?= $active ? 'inactive' : 'active' ?>">
                            <?php if ($active): ?>
                                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-slash-circle me-1"></i>Deactivate</button>
                            <?php else: ?>
                                <button class="btn btn-sm btn-outline-success"><i class="bi bi-check-circle me-1"></i>Activate</button>
                            <?php endif; ?>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
