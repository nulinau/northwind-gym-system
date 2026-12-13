<?php
/**
 * Staff page: one trainer - profile, deactivate / re-activate, assigned class sessions.
 *   trainer_view.php?id=3             upcoming sessions (FR_5.4)
 *   trainer_view.php?id=3&view=past   finished sessions
 * A trainer with upcoming sessions can't be deactivated until they are reassigned (FR_5.6).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id   = (int) ($_GET['id'] ?? 0);
$view = ($_GET['view'] ?? '') === 'past' ? 'past' : 'upcoming';
$now  = date('Y-m-d H:i:s');

$stmt = db()->prepare('SELECT * FROM trainers WHERE id = ?');
$stmt->execute([$id]);
$trainer = $stmt->fetch();
if (!$trainer) {
    set_flash('danger', 'Trainer not found.');
    redirect('trainers.php');
}

// Not cancelled and not finished yet (same rule as bookings.php).
$upcomingStmt = db()->prepare(
    "SELECT COUNT(*) FROM class_schedules
      WHERE trainer_id = ? AND status = 'scheduled' AND TIMESTAMP(schedule_date, end_time) >= ?"
);
$upcomingStmt->execute([$id, $now]);
$upcoming = (int) $upcomingStmt->fetchColumn();

// ---- Deactivate / re-activate ----
if (is_post()) {
    $activate = post_string('new_status') === 'active';
    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
    } elseif ($activate) {
        db()->prepare("UPDATE trainers SET status = 'active' WHERE id = ?")->execute([$id]);
        set_flash('success', 'Trainer re-activated. They can be assigned to classes again.');
    } else {
        // One statement: the "no upcoming sessions" check and the deactivation can't be split by a new assignment.
        $stmt = db()->prepare(
            "UPDATE trainers SET status = 'inactive'
              WHERE id = ? AND NOT EXISTS (
                    SELECT 1 FROM class_schedules s
                     WHERE s.trainer_id = trainers.id AND s.status = 'scheduled'
                       AND TIMESTAMP(s.schedule_date, s.end_time) >= ?)"
        );
        $stmt->execute([$id, $now]);
        if ($stmt->rowCount()) {
            set_flash('success', 'Trainer deactivated. They can no longer be assigned to classes; past sessions are kept.');
        } else {
            set_flash('danger', "Can't deactivate: {$trainer['full_name']} has upcoming class session(s). Reassign them first.");
        }
    }
    redirect('trainer_view.php?id=' . $id);
}

// ---- Assigned sessions ----
// ponytail: 100 sessions max, same as bookings.php; add paging if needed.
$sessions = db()->prepare(
    "SELECT s.id, s.schedule_date, s.start_time, s.end_time, s.room, s.status, c.class_name
       FROM class_schedules s
       JOIN fitness_classes c ON c.id = s.class_id
      WHERE s.trainer_id = ? AND TIMESTAMP(s.schedule_date, s.end_time) " . ($view === 'past' ? '<' : '>=') . " ?
      ORDER BY s.schedule_date " . ($view === 'past' ? 'DESC' : 'ASC') . ", s.start_time " . ($view === 'past' ? 'DESC' : 'ASC') . "
      LIMIT 100"
);
$sessions->execute([$id, $now]);
$sessions = $sessions->fetchAll();

$active    = $trainer['status'] === 'active';
$viewUrl   = fn (string $v) => url('trainer_view.php?id=' . $id . ($v === 'past' ? '&view=past' : ''));
$pageTitle = $trainer['full_name'];
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('trainers.php')) ?>">Trainers</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= e($trainer['full_name']) ?></li>
    </ol>
</nav>

<div class="d-flex flex-wrap justify-content-between align-items-start mb-3 gap-2">
    <div class="d-flex align-items-center gap-3">
        <?= trainer_avatar($trainer, 96) ?>
        <div>
            <h1 class="h3 mb-1"><?= e($trainer['full_name']) ?></h1>
            <span class="text-muted me-2"><?= e($trainer['specialization'] ?: 'No specialisation') ?></span>
            <span class="badge text-bg-<?= $active ? 'success' : 'secondary' ?>"><?= $active ? 'Active' : 'Deactivated' ?></span>
        </div>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('trainer_form.php?id=' . $id)) ?>" class="btn btn-outline-primary"><i class="bi bi-pencil me-1"></i>Edit</a>
        <form method="post"
              <?= $active ? 'onsubmit="return confirm(' . e(json_encode("Deactivate {$trainer['full_name']}? They can't be assigned to new classes.")) . ')"' : '' ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="new_status" value="<?= $active ? 'inactive' : 'active' ?>">
            <?php if ($active): ?>
                <button class="btn btn-outline-danger" <?= $upcoming ? 'disabled title="Reassign upcoming sessions first"' : '' ?>>
                    <i class="bi bi-person-x me-1"></i>Deactivate
                </button>
            <?php else: ?>
                <button class="btn btn-outline-success"><i class="bi bi-person-check me-1"></i>Re-activate</button>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php if ($active && $upcoming): ?>
    <div class="alert alert-info small py-2">
        <i class="bi bi-info-circle me-1"></i><?= $upcoming ?> upcoming session(s) assigned. Reassign them to another trainer before deactivating.
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h6 text-muted mb-3">Profile</h2>
                <dl class="row mb-0">
                    <dt class="col-4 fw-normal text-muted">Email</dt><dd class="col-8 text-break"><?= e($trainer['email']) ?></dd>
                    <dt class="col-4 fw-normal text-muted">Phone</dt><dd class="col-8"><?= e($trainer['phone'] ?: '—') ?></dd>
                    <dt class="col-4 fw-normal text-muted">Since</dt><dd class="col-8"><?= e(date('j M Y', strtotime($trainer['created_at']))) ?></dd>
                </dl>
                <?php if ($trainer['bio']): ?>
                    <h2 class="h6 text-muted mt-3">Bio</h2>
                    <p class="mb-0"><?= nl2br(e($trainer['bio'])) ?></p>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body pb-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h2 class="h5 mb-3"><i class="bi bi-calendar-week me-1"></i>Assigned classes</h2>
                <ul class="nav nav-pills mb-3">
                    <li class="nav-item"><a class="nav-link py-1 <?= $view === 'upcoming' ? 'active' : '' ?>" href="<?= e($viewUrl('upcoming')) ?>">Upcoming</a></li>
                    <li class="nav-item"><a class="nav-link py-1 <?= $view === 'past' ? 'active' : '' ?>" href="<?= e($viewUrl('past')) ?>">Past</a></li>
                </ul>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr><th>Date &amp; time</th><th>Class</th><th>Room</th><th>Status</th><th class="text-end"></th></tr>
                    </thead>
                    <tbody>
                    <?php if (!$sessions): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No <?= $view ?> class sessions.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($sessions as $s): $cancelled = $s['status'] === 'cancelled'; ?>
                        <tr class="<?= $cancelled ? 'text-muted' : '' ?>">
                            <td class="text-nowrap">
                                <div class="fw-semibold"><?= e(date('D, j M Y', strtotime($s['schedule_date']))) ?></div>
                                <div class="small"><?= e(substr($s['start_time'], 0, 5)) ?>–<?= e(substr($s['end_time'], 0, 5)) ?></div>
                            </td>
                            <td><?= e($s['class_name']) ?></td>
                            <td><?= e($s['room'] ?? '—') ?></td>
                            <td>
                                <span class="badge text-bg-<?= $cancelled ? 'secondary' : ($s['status'] === 'completed' ? 'success' : 'primary') ?>">
                                    <?= e(ucfirst($s['status'])) ?>
                                </span>
                            </td>
                            <td class="text-end">
                                <a href="<?= e(url('class_roster.php?id=' . $s['id'])) ?>" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-people me-1"></i>Roster
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
