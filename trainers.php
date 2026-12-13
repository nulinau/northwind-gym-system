<?php
/**
 * Staff page: trainer list with search and status filter (FR_5.1).
 * Trainers are never deleted - deactivate them on trainer_view.php.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$q      = trim((string) ($_GET['q'] ?? ''));
$status = in_array($_GET['status'] ?? '', ['active', 'inactive'], true) ? $_GET['status'] : '';

$where  = ['1'];
$params = [date('Y-m-d H:i:s')];          // for the upcoming-sessions count below
if ($q !== '') {
    $like    = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(t.full_name LIKE ? OR t.email LIKE ? OR t.phone LIKE ? OR t.specialization LIKE ?)';
    array_push($params, $like, $like, $like, $like);
}
if ($status !== '') {
    $where[]  = 't.status = ?';
    $params[] = $status;
}

// "Upcoming" = not cancelled and not finished yet (same rule as bookings.php).
$stmt = db()->prepare(
    "SELECT t.*,
            (SELECT COUNT(*) FROM class_schedules s
              WHERE s.trainer_id = t.id AND s.status = 'scheduled'
                AND TIMESTAMP(s.schedule_date, s.end_time) >= ?) AS upcoming
       FROM trainers t
      WHERE " . implode(' AND ', $where) . "
      ORDER BY t.status = 'inactive', t.full_name"
);
$stmt->execute($params);
$trainers = $stmt->fetchAll();

$pageTitle = 'Trainers';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <h1 class="h3 mb-0">Trainers</h1>
    <a href="<?= e(url('trainer_form.php')) ?>" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Add Trainer</a>
</div>

<form method="get" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-center">
        <div class="col-md-7">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="search" class="form-control" name="q" value="<?= e($q) ?>"
                       placeholder="Search by name, email, phone or specialisation" aria-label="Search trainers">
            </div>
        </div>
        <div class="col-md-3">
            <select name="status" class="form-select" aria-label="Status">
                <option value="">All trainers</option>
                <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Deactivated</option>
            </select>
        </div>
        <div class="col-md-2 d-grid"><button class="btn btn-outline-primary">Filter</button></div>
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr><th>Trainer</th><th>Contact</th><th>Upcoming classes</th><th>Status</th><th class="text-end"></th></tr>
            </thead>
            <tbody>
            <?php if (!$trainers): ?>
                <tr><td colspan="5" class="text-center text-muted py-4">
                    <?= $q !== '' || $status !== '' ? 'No trainers match your filters.' : 'No trainers yet. Click "Add Trainer" to add one.' ?>
                </td></tr>
            <?php endif; ?>
            <?php foreach ($trainers as $t): $active = $t['status'] === 'active'; ?>
                <tr class="<?= $active ? '' : 'text-muted' ?>">
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <?= trainer_avatar($t) ?>
                            <div>
                                <div class="fw-semibold"><?= e($t['full_name']) ?></div>
                                <div class="small text-muted"><?= e($t['specialization'] ?: '—') ?></div>
                            </div>
                        </div>
                    </td>
                    <td class="small">
                        <div><?= e($t['email']) ?></div>
                        <div><?= e($t['phone'] ?? '') ?></div>
                    </td>
                    <td><?= (int) $t['upcoming'] ?></td>
                    <td>
                        <span class="badge text-bg-<?= $active ? 'success' : 'secondary' ?>"><?= $active ? 'Active' : 'Deactivated' ?></span>
                    </td>
                    <td class="text-end">
                        <a href="<?= e(url('trainer_view.php?id=' . $t['id'])) ?>" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-person-lines-fill me-1"></i>Details
                        </a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
