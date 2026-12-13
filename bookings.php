<?php
/**
 * Staff page: class sessions with how full they are. Click one to see its roster.
 *   bookings.php            upcoming sessions (not finished yet), soonest first
 *   bookings.php?view=past  finished sessions, newest first
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$view = ($_GET['view'] ?? '') === 'past' ? 'past' : 'upcoming';
$date = is_string($_GET['date'] ?? null) && is_valid_date($_GET['date']) ? $_GET['date'] : '';
$now  = date('Y-m-d H:i:s');

$where  = [$view === 'past' ? 'TIMESTAMP(s.schedule_date, s.end_time) < ?' : 'TIMESTAMP(s.schedule_date, s.end_time) >= ?'];
$params = [$now];
if ($date !== '') {
    $where[]  = 's.schedule_date = ?';
    $params[] = $date;
}

// "taken" = spots used: booked, attended and no-show all held a place; cancelled did not.
// ponytail: 100 sessions max; add paging if past sessions grow beyond that.
$stmt = db()->prepare(
    "SELECT s.id, s.schedule_date, s.start_time, s.end_time, s.room, s.capacity, s.status,
            c.class_name, t.full_name AS trainer_name,
            COUNT(CASE WHEN b.status IN ('booked','attended','no_show') THEN 1 END) AS taken
       FROM class_schedules s
       JOIN fitness_classes c ON c.id = s.class_id
       LEFT JOIN trainers t   ON t.id = s.trainer_id
       LEFT JOIN bookings b   ON b.schedule_id = s.id
      WHERE " . implode(' AND ', $where) . '
      GROUP BY s.id
      ORDER BY s.schedule_date ' . ($view === 'past' ? 'DESC' : 'ASC') . ', s.start_time ' . ($view === 'past' ? 'DESC' : 'ASC') . '
      LIMIT 100'
);
$stmt->execute($params);
$sessions = $stmt->fetchAll();

$pageTitle = 'Session Rosters';
require __DIR__ . '/includes/header.php';
?>
<h1 class="h3 mb-1">Session Rosters</h1>
<p class="text-muted mb-3">Who's in each session: open one to add or remove members and mark attendance.</p>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <ul class="nav nav-pills">
        <li class="nav-item">
            <a class="nav-link <?= $view === 'upcoming' ? 'active' : '' ?>" href="<?= e(url('bookings.php')) ?>">Upcoming</a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?= $view === 'past' ? 'active' : '' ?>" href="<?= e(url('bookings.php?view=past')) ?>">Past</a>
        </li>
    </ul>
    <form method="get" class="d-flex gap-2">
        <?php if ($view === 'past'): ?><input type="hidden" name="view" value="past"><?php endif; ?>
        <input type="date" class="form-control" name="date" value="<?= e($date) ?>" aria-label="Filter by date">
        <button class="btn btn-outline-primary">Filter</button>
        <?php if ($date !== ''): ?>
            <a href="<?= e(url('bookings.php' . ($view === 'past' ? '?view=past' : ''))) ?>" class="btn btn-outline-secondary">Clear</a>
        <?php endif; ?>
    </form>
</div>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr><th>Date &amp; time</th><th>Class</th><th>Trainer</th><th>Room</th><th style="min-width: 180px">Booked</th><th class="text-end"></th></tr>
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
                $percent   = min(100, (int) round($taken / $capacity * 100));
                $cancelled = $s['status'] === 'cancelled'; ?>
                <tr class="<?= $cancelled ? 'text-muted' : '' ?>">
                    <td class="text-nowrap">
                        <div class="fw-semibold"><?= e(date('D, j M Y', strtotime($s['schedule_date']))) ?></div>
                        <div class="small"><?= e(substr($s['start_time'], 0, 5)) ?>–<?= e(substr($s['end_time'], 0, 5)) ?></div>
                    </td>
                    <td><?= e($s['class_name']) ?></td>
                    <td><?= e($s['trainer_name'] ?? '—') ?></td>
                    <td><?= e($s['room'] ?? '—') ?></td>
                    <td>
                        <?php if ($cancelled): ?>
                            <span class="badge text-bg-secondary">Class cancelled</span>
                        <?php else: ?>
                            <div class="d-flex justify-content-between small mb-1">
                                <span><?= $taken ?> / <?= $capacity ?></span>
                                <?php if ($taken >= $capacity): ?><span class="badge text-bg-danger">Full</span><?php endif; ?>
                            </div>
                            <div class="progress" style="height: 6px" role="progressbar" aria-label="Spots booked"
                                 aria-valuenow="<?= $taken ?>" aria-valuemin="0" aria-valuemax="<?= $capacity ?>">
                                <div class="progress-bar <?= $percent >= 100 ? 'bg-danger' : ($percent >= 80 ? 'bg-warning' : '') ?>"
                                     style="width: <?= $percent ?>%"></div>
                            </div>
                        <?php endif; ?>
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
<?php require __DIR__ . '/includes/footer.php'; ?>
