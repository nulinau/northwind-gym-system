<?php
/**
 * Staff page: class types (e.g. Morning Yoga) - list, deactivate / re-activate.
 * Class types are never deleted. A deactivated type can't be used for new sessions;
 * sessions already scheduled with it are kept.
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
        $stmt = db()->prepare('UPDATE fitness_classes SET status = ? WHERE id = ?');
        $stmt->execute([$newStatus, (int) ($_POST['class_id'] ?? 0)]);
        if ($stmt->rowCount()) {
            set_flash('success', $newStatus === 'active'
                ? 'Class re-activated.'
                : 'Class deactivated. It can no longer be scheduled; sessions already scheduled are kept.');
        }
    }
    redirect('classes.php');
}

$stmt = db()->prepare(
    "SELECT c.*,
            (SELECT COUNT(*) FROM class_schedules s
              WHERE s.class_id = c.id AND s.status = 'scheduled'
                AND TIMESTAMP(s.schedule_date, s.end_time) >= ?) AS upcoming
       FROM fitness_classes c
      ORDER BY c.status = 'inactive', c.class_name"
);
$stmt->execute([date('Y-m-d H:i:s')]);
$classes = $stmt->fetchAll();

$pageTitle = 'Class Types';
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('schedule.php')) ?>">Schedule</a></li>
        <li class="breadcrumb-item active" aria-current="page">Class Types</li>
    </ol>
</nav>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <h1 class="h3 mb-0">Class Types</h1>
    <a href="<?= e(url('class_form.php')) ?>" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Add Class</a>
</div>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Class</th><th class="text-center">Default capacity</th><th>Duration</th>
                    <th class="text-center">Upcoming sessions</th><th>Status</th><th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$classes): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No classes yet. Click "Add Class" to create one, e.g. Morning Yoga.</td></tr>
            <?php endif; ?>
            <?php foreach ($classes as $c): $active = $c['status'] === 'active'; ?>
                <tr class="<?= $active ? '' : 'text-muted' ?>">
                    <td>
                        <div class="fw-semibold"><?= e($c['class_name']) ?></div>
                        <?php if ($c['description']): ?>
                            <div class="small text-muted"><?= e(mb_strimwidth($c['description'], 0, 90, '…')) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="text-center"><?= (int) $c['default_capacity'] ?></td>
                    <td class="text-nowrap"><?= (int) $c['duration_minutes'] ?> min</td>
                    <td class="text-center"><?= (int) $c['upcoming'] ?></td>
                    <td><span class="badge text-bg-<?= $active ? 'success' : 'secondary' ?>"><?= $active ? 'Active' : 'Deactivated' ?></span></td>
                    <td class="text-end text-nowrap">
                        <a href="<?= e(url('class_form.php?id=' . $c['id'])) ?>" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-pencil me-1"></i>Edit
                        </a>
                        <form method="post" class="d-inline"
                              <?= $active ? 'onsubmit="return confirm(' . e(json_encode("Deactivate {$c['class_name']}? It can no longer be scheduled.")) . ')"' : '' ?>>
                            <?= csrf_field() ?>
                            <input type="hidden" name="class_id" value="<?= (int) $c['id'] ?>">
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
