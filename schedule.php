<?php
/**
 * Staff page: class schedule - sessions with trainer and booked / remaining slots.
 *   schedule.php                   upcoming sessions (not finished yet), soonest first
 *   schedule.php?view=past         finished sessions, newest first
 *   schedule.php?date=2026-11-24   one day only
 * Sessions can be edited or cancelled until they start. Cancelling also cancels their bookings.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$view = ($_GET['view'] ?? '') === 'past' ? 'past' : 'upcoming';
$date = is_string($_GET['date'] ?? null) && is_valid_date($_GET['date']) ? $_GET['date'] : '';
$now  = date('Y-m-d H:i:s');
$back = 'schedule.php?' . http_build_query(array_filter(['view' => $view === 'past' ? 'past' : '', 'date' => $date]));

// ---- Cancel a session ----
if (is_post()) {
    $sessionId = (int) ($_POST['schedule_id'] ?? 0);
    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
    } else {
        $pdo = db();
        $pdo->beginTransaction();
        // Only sessions that haven't started; the session and its bookings are cancelled together.
        $stmt = $pdo->prepare(
            "UPDATE class_schedules SET status = 'cancelled'
              WHERE id = ? AND status = 'scheduled' AND TIMESTAMP(schedule_date, start_time) > ?"
        );
        $stmt->execute([$sessionId, $now]);
        if ($stmt->rowCount()) {
            $freed = $pdo->prepare("UPDATE bookings SET status = 'cancelled' WHERE schedule_id = ? AND status = 'booked'");
            $freed->execute([$sessionId]);
            $pdo->commit();
            set_flash('success', 'Session cancelled.'
                . ($freed->rowCount() ? ' ' . $freed->rowCount() . ' booking(s) were cancelled as well.' : ''));
        } else {
            $pdo->rollBack();
            set_flash('danger', 'That session has already started or was already cancelled.');
        }
    }
    redirect($back);
}

// ---- List ----
$where  = [$view === 'past' ? 'TIMESTAMP(s.schedule_date, s.end_time) < ?' : 'TIMESTAMP(s.schedule_date, s.end_time) >= ?'];
$params = [$now];
if ($date !== '') {
    $where[]  = 's.schedule_date = ?';
    $params[] = $date;
}
$order = $view === 'past' ? 'DESC' : 'ASC';

// ponytail: 100 sessions max, same as bookings.php; add paging if needed.
$stmt = db()->prepare(
    'SELECT s.*, c.class_name, t.full_name AS trainer_name, t.photo AS trainer_photo, t.specialization,
            ' . SPOTS_TAKEN_SQL . ' AS taken
       FROM class_schedules s
       JOIN fitness_classes c ON c.id = s.class_id
       LEFT JOIN trainers t   ON t.id = s.trainer_id
       LEFT JOIN bookings b   ON b.schedule_id = s.id
      WHERE ' . implode(' AND ', $where) . "
      GROUP BY s.id
      ORDER BY s.schedule_date $order, s.start_time $order
      LIMIT 100"
);
$stmt->execute($params);
$sessions = $stmt->fetchAll();

$tabUrl    = fn (string $v) => url('schedule.php?' . http_build_query(array_filter(['view' => $v === 'past' ? 'past' : '', 'date' => $date])));
$pageTitle = 'Class Schedule';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <h1 class="h3 mb-0">Class Schedule</h1>
    <div class="d-flex gap-2">
        <a href="<?= e(url($back)) ?>" class="btn btn-outline-secondary" title="Refresh"><i class="bi bi-arrow-clockwise me-1"></i>Refresh</a>
        <a href="<?= e(url('classes.php')) ?>" class="btn btn-outline-primary"><i class="bi bi-collection me-1"></i>Class Types</a>
        <a href="<?= e(url('schedule_form.php' . ($date !== '' && $date >= date('Y-m-d') ? '?date=' . $date : ''))) ?>" class="btn btn-primary">
            <i class="bi bi-plus-lg me-1"></i>Add Session
        </a>
    </div>
</div>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <ul class="nav nav-pills">
        <li class="nav-item"><a class="nav-link <?= $view === 'upcoming' ? 'active' : '' ?>" href="<?= e($tabUrl('upcoming')) ?>">Upcoming</a></li>
        <li class="nav-item"><a class="nav-link <?= $view === 'past' ? 'active' : '' ?>" href="<?= e($tabUrl('past')) ?>">Past</a></li>
    </ul>
    <form method="get" class="d-flex gap-2">
        <?php if ($view === 'past'): ?><input type="hidden" name="view" value="past"><?php endif; ?>
        <input type="date" class="form-control" name="date" value="<?= e($date) ?>" aria-label="Filter by date">
        <button class="btn btn-outline-primary">Filter</button>
        <?php if ($date !== ''): ?>
            <a href="<?= e(url('schedule.php' . ($view === 'past' ? '?view=past' : ''))) ?>" class="btn btn-outline-secondary">Clear</a>
        <?php endif; ?>
    </form>
</div>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr><th>Date &amp; time</th><th>Class</th><th>Trainer</th><th>Room</th><th style="min-width: 170px">Slots</th><th class="text-end">Actions</th></tr>
            </thead>
            <tbody>
            <?php if (!$sessions): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">
                    No <?= $view ?> class sessions<?= $date !== '' ? ' on ' . e($date) : '' ?>.
                </td></tr>
            <?php endif; ?>
            <?php foreach ($sessions as $s):
                $taken     = (int) $s['taken'];
                $capacity  = (int) $s['capacity'];
                $remaining = max(0, $capacity - $taken);
                $percent   = min(100, (int) round($taken / $capacity * 100));
                $cancelled = $s['status'] === 'cancelled';
                $editable  = !$cancelled && !session_started($s); ?>
                <tr class="<?= $cancelled ? 'text-muted' : '' ?>">
                    <td class="text-nowrap">
                        <div class="fw-semibold"><?= e(date('D, j M Y', strtotime($s['schedule_date']))) ?></div>
                        <div class="small"><?= e(hm($s['start_time'])) ?>–<?= e(hm($s['end_time'])) ?></div>
                    </td>
                    <td><?= e($s['class_name']) ?></td>
                    <td>
                        <?php if ($s['trainer_name']): ?>
                            <div class="d-flex align-items-center gap-2">
                                <?= trainer_avatar(['full_name' => $s['trainer_name'], 'photo' => $s['trainer_photo']], 32) ?>
                                <div>
                                    <div><?= e($s['trainer_name']) ?></div>
                                    <?php if ($s['specialization']): ?><div class="small text-muted"><?= e($s['specialization']) ?></div><?php endif; ?>
                                </div>
                            </div>
                        <?php else: ?>
                            <span class="badge text-bg-warning">No trainer</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($s['room'] ?? '—') ?></td>
                    <td>
                        <?php if ($cancelled): ?>
                            <span class="badge text-bg-secondary">Cancelled</span>
                        <?php else: ?>
                            <div class="d-flex justify-content-between small mb-1">
                                <span><?= $taken ?> booked</span>
                                <?php if ($remaining === 0): ?>
                                    <span class="badge text-bg-danger">Full</span>
                                <?php else: ?>
                                    <span class="text-muted"><?= $remaining ?> left</span>
                                <?php endif; ?>
                            </div>
                            <div class="progress" style="height: 6px" role="progressbar" aria-label="Slots booked"
                                 aria-valuenow="<?= $taken ?>" aria-valuemin="0" aria-valuemax="<?= $capacity ?>">
                                <div class="progress-bar <?= $percent >= 100 ? 'bg-danger' : ($percent >= 80 ? 'bg-warning' : '') ?>"
                                     style="width: <?= $percent ?>%"></div>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td class="text-end text-nowrap">
                        <?php if ($editable): ?>
                            <a href="<?= e(url('schedule_form.php?id=' . $s['id'])) ?>" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-pencil me-1"></i>Edit
                            </a>
                            <form method="post" class="d-inline"
                                  onsubmit="return confirm(<?= e(json_encode("Cancel {$s['class_name']} on " . date('j M', strtotime($s['schedule_date'])) . ' at ' . hm($s['start_time']) . '?' . ($taken ? " The $taken booking(s) will be cancelled too." : '') . ' This cannot be undone.')) ?>)">
                                <?= csrf_field() ?>
                                <input type="hidden" name="schedule_id" value="<?= (int) $s['id'] ?>">
                                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Cancel</button>
                            </form>
                        <?php endif; ?>
                        <a href="<?= e(url('class_roster.php?id=' . $s['id'])) ?>" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-people me-1"></i>Roster
                        </a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
