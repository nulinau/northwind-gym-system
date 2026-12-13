<?php
/**
 * Staff dashboard: "today at the gym".
 * Stat cards, today's classes, and a "needs attention" list (plan requests, expiring memberships,
 * equipment due for service). Every number links to the page where it is handled.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();   // <- this one line protects the page

$today = date('Y-m-d');
$week  = date('Y-m-d', strtotime('+7 days'));
$now   = date('Y-m-d H:i:s');

// ---- Stat cards (one query) ----
$stmt = db()->prepare(
    "SELECT
        (SELECT COUNT(*) FROM members WHERE status = 'active' AND membership_end >= ?)                   AS active_members,
        (SELECT COUNT(*) FROM members WHERE status = 'active' AND membership_end BETWEEN ? AND ?)        AS expiring,
        (SELECT COUNT(*) FROM class_schedules WHERE schedule_date = ? AND status = 'scheduled')          AS classes_today,
        (SELECT COUNT(*) FROM bookings b JOIN class_schedules s ON s.id = b.schedule_id
          WHERE s.schedule_date = ? AND s.status = 'scheduled'
            AND b.status IN ('booked','attended','no_show'))                                             AS bookings_today,
        (SELECT COUNT(*) FROM membership_requests WHERE status = 'pending')                              AS pending,
        (SELECT COUNT(*) FROM equipment WHERE status <> 'retired' AND next_maintenance_date <= ?)        AS equipment_due,
        (SELECT COUNT(*) FROM equipment WHERE status <> 'retired' AND next_maintenance_date < ?)         AS equipment_overdue"
);
$stmt->execute([$today, $today, $week, $today, $today, $week, $today]);
$n = array_map('intval', $stmt->fetch());

// [label, number, icon, colour, link, small note]
$cards = [
    ['Active members',        $n['active_members'], 'bi-people-fill',          'blue',   'members.php?membership=valid', 'with a valid membership'],
    ['Classes today',         $n['classes_today'],  'bi-calendar-event-fill',  'teal',   'schedule.php?date=' . $today, 'scheduled sessions'],
    ['Bookings today',        $n['bookings_today'], 'bi-ticket-perforated-fill', 'purple', 'bookings.php?date=' . $today, 'spots taken'],
    ['Plan requests',         $n['pending'],        'bi-hourglass-split',      'amber',  'members.php?view=requests', 'waiting for payment'],
    ['Expiring this week',    $n['expiring'],       'bi-alarm-fill',           'orange', 'members.php?membership=renew&status=active', 'memberships end within 7 days'],
    ['Equipment service',     $n['equipment_due'],  'bi-tools',                'red',    'equipment.php?service=' . ($n['equipment_overdue'] ? 'overdue' : 'due_soon'),
                              $n['equipment_overdue'] ? $n['equipment_overdue'] . ' overdue' : 'due within 7 days'],
];

// ---- Today's classes ----
$stmt = db()->prepare(
    'SELECT s.id, s.start_time, s.end_time, s.room, s.capacity, s.status, s.schedule_date, c.class_name,
            t.full_name AS trainer_name, t.photo AS trainer_photo,
            ' . SPOTS_TAKEN_SQL . ' AS taken
       FROM class_schedules s
       JOIN fitness_classes c ON c.id = s.class_id
       LEFT JOIN trainers t   ON t.id = s.trainer_id
       LEFT JOIN bookings b   ON b.schedule_id = s.id
      WHERE s.schedule_date = ?
      GROUP BY s.id
      ORDER BY s.start_time'
);
$stmt->execute([$today]);
$todayClasses = $stmt->fetchAll();

// ---- Needs attention (5 of each, most urgent first) ----
$requests = db()->query(
    "SELECT m.id, m.full_name, p.plan_name, r.created_at FROM membership_requests r
       JOIN members m ON m.id = r.member_id JOIN membership_plans p ON p.id = r.plan_id
      WHERE r.status = 'pending' ORDER BY r.created_at LIMIT 5"
)->fetchAll();

$expiring = db()->prepare(
    "SELECT id, full_name, membership_end FROM members
      WHERE status = 'active' AND membership_end BETWEEN ? AND ? ORDER BY membership_end LIMIT 5"
);
$expiring->execute([$today, $week]);
$expiring = $expiring->fetchAll();

$equipment = db()->prepare(
    "SELECT id, equipment_name, next_maintenance_date FROM equipment
      WHERE status <> 'retired' AND next_maintenance_date <= ? ORDER BY next_maintenance_date LIMIT 5"
);
$equipment->execute([$week]);
$equipment = $equipment->fetchAll();

$hour      = (int) date('G');
$greeting  = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', trim($admin['full_name']))[0];
$daysText  = function (string $date) use ($today): string {
    $d = (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable($date))->format('%r%a');
    return match (true) { $d < 0 => abs($d) . 'd overdue', $d === 0 => 'today', $d === 1 => 'tomorrow', default => "in {$d}d" };
};

// The ready-made manager account (database.sql) starts with password 1234 - remind them to change it.
$defaultPassword = false;
if ($admin['role'] === 'manager') {
    $hash = db()->prepare('SELECT password_hash FROM admins WHERE id = ?');
    $hash->execute([$admin['id']]);
    $defaultPassword = password_verify('1234', (string) $hash->fetchColumn());
}

$pageTitle = 'Dashboard';
require __DIR__ . '/includes/header.php';
?>
<?php if ($defaultPassword): ?>
    <div class="alert alert-warning d-flex flex-wrap align-items-center gap-2">
        <i class="bi bi-shield-exclamation"></i>
        <span class="me-auto">You're still using the default manager password (<strong>1234</strong>). Anyone who installs this system knows it.</span>
        <a href="<?= e(url('staff.php#password')) ?>" class="btn btn-sm btn-warning">Change it now</a>
    </div>
<?php endif; ?>
<!-- Welcome banner (same pattern as the login page) -->
<div class="dash-hero hero-pattern mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3">
        <div>
            <div class="small text-uppercase opacity-75 mb-1"><?= e(date('l, j F Y')) ?></div>
            <h1 class="display-font dash-title mb-1"><?= e($greeting) ?>, <?= e($firstName) ?></h1>
            <div class="opacity-75 small">
                Here's what's happening at the gym today.
                <?php if ($admin['last_login_at']): ?>· Logged in <?= e(date('H:i', strtotime($admin['last_login_at']))) ?><?php endif; ?>
            </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="<?= e(url('schedule_form.php')) ?>" class="btn btn-light btn-sm fw-semibold"><i class="bi bi-calendar-plus me-1"></i>Add Session</a>
            <a href="<?= e(url('member_form.php')) ?>" class="btn btn-outline-light btn-sm"><i class="bi bi-person-plus me-1"></i>Add Member</a>
            <a href="<?= e(url('equipment_form.php')) ?>" class="btn btn-outline-light btn-sm"><i class="bi bi-plus-lg me-1"></i>Add Equipment</a>
        </div>
    </div>
</div>

<!-- Stat cards -->
<div class="row g-3 mb-4">
    <?php foreach ($cards as [$label, $count, $icon, $color, $href, $note]): ?>
        <div class="col-6 col-md-4 col-xl-2">
            <a href="<?= e(url($href)) ?>" class="card stat-card stat-<?= e($color) ?> h-100 text-decoration-none <?= $count && in_array($color, ['amber', 'orange', 'red'], true) ? 'stat-alert' : '' ?>">
                <div class="card-body">
                    <div class="stat-icon mb-3"><i class="bi <?= e($icon) ?>"></i></div>
                    <div class="stat-number display-font"><?= $count ?></div>
                    <div class="fw-semibold text-body small"><?= e($label) ?></div>
                    <div class="text-muted stat-note"><?= e($note) ?></div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>

<div class="row g-4">
    <!-- Today's classes -->
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100 dash-card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h5 mb-0"><i class="bi bi-calendar-week me-2 text-primary"></i>Today's classes</h2>
                    <a href="<?= e(url('schedule.php')) ?>" class="small text-decoration-none">Full schedule <i class="bi bi-arrow-right"></i></a>
                </div>

                <?php if (!$todayClasses): ?>
                    <div class="empty-state">
                        <i class="bi bi-calendar2-plus"></i>
                        <p class="mb-2">No classes scheduled today.</p>
                        <a href="<?= e(url('schedule_form.php')) ?>" class="btn btn-sm btn-primary">Add a session</a>
                    </div>
                <?php else: ?>
                    <ul class="timeline list-unstyled mb-0">
                        <?php foreach ($todayClasses as $s):
                            $taken = (int) $s['taken'];
                            $cap   = (int) $s['capacity'];
                            [$state, $stateColor] = match (true) {
                                $s['status'] === 'cancelled'                     => ['Cancelled', 'secondary'],
                                $today . ' ' . $s['end_time'] < $now             => ['Finished', 'light'],
                                session_started($s)                              => ['In progress', 'success'],
                                default                                          => ['Upcoming', 'primary'],
                            }; ?>
                            <li class="timeline-item <?= $state === 'In progress' ? 'is-live' : '' ?> <?= in_array($state, ['Finished', 'Cancelled'], true) ? 'is-done' : '' ?>">
                                <div class="timeline-time"><?= e(hm($s['start_time'])) ?><span><?= e(hm($s['end_time'])) ?></span></div>
                                <div class="timeline-body">
                                    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                        <div>
                                            <div class="fw-semibold"><?= e($s['class_name']) ?></div>
                                            <div class="small text-muted d-flex align-items-center gap-2 mt-1">
                                                <?php if ($s['trainer_name']): ?>
                                                    <?= trainer_avatar(['full_name' => $s['trainer_name'], 'photo' => $s['trainer_photo']], 22) ?><?= e($s['trainer_name']) ?>
                                                <?php else: ?>
                                                    <span class="text-warning-emphasis"><i class="bi bi-exclamation-circle me-1"></i>No trainer</span>
                                                <?php endif; ?>
                                                <?php if ($s['room']): ?><span>· <?= e($s['room']) ?></span><?php endif; ?>
                                            </div>
                                        </div>
                                        <div class="text-end">
                                            <span class="badge text-bg-<?= e($stateColor) ?> <?= $stateColor === 'light' ? 'border' : '' ?>"><?= e($state) ?></span>
                                            <a href="<?= e(url('class_roster.php?id=' . $s['id'])) ?>" class="d-block small mt-1 text-decoration-none">Roster</a>
                                        </div>
                                    </div>
                                    <?php if ($s['status'] !== 'cancelled'): ?>
                                        <div class="d-flex align-items-center gap-2 mt-2">
                                            <div class="progress flex-grow-1" style="height: 6px" role="progressbar" aria-label="Spots booked"
                                                 aria-valuenow="<?= $taken ?>" aria-valuemin="0" aria-valuemax="<?= $cap ?>">
                                                <div class="progress-bar <?= $taken >= $cap ? 'bg-danger' : ($taken / $cap >= 0.8 ? 'bg-warning' : '') ?>"
                                                     style="width: <?= min(100, (int) round($taken / $cap * 100)) ?>%"></div>
                                            </div>
                                            <span class="small text-muted text-nowrap"><?= $taken ?>/<?= $cap ?><?= $taken >= $cap ? ' · Full' : '' ?></span>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Needs attention -->
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100 dash-card">
            <div class="card-body">
                <h2 class="h5 mb-3"><i class="bi bi-bell me-2 text-warning"></i>Needs attention</h2>

                <?php if (!$requests && !$expiring && !$equipment): ?>
                    <div class="empty-state">
                        <i class="bi bi-check2-circle text-success"></i>
                        <p class="mb-0">All clear. Nothing needs your attention right now.</p>
                    </div>
                <?php endif; ?>

                <?php foreach ([
                    ['Plan requests', 'bi-hourglass-split', 'amber', $requests,
                        fn ($r) => [$r['full_name'], $r['plan_name'], 'Review', 'membership.php?id=' . $r['id']]],
                    ['Expiring memberships', 'bi-alarm', 'orange', $expiring,
                        fn ($r) => [$r['full_name'], 'Ends ' . $daysText($r['membership_end']), 'Renew', 'membership.php?id=' . $r['id']]],
                    ['Equipment service', 'bi-tools', 'red', $equipment,
                        fn ($r) => [$r['equipment_name'], 'Service ' . $daysText($r['next_maintenance_date']), 'Open', 'equipment_view.php?id=' . $r['id']]],
                ] as [$title, $icon, $color, $rows, $row]): if (!$rows) continue; ?>
                    <div class="attention-group stat-<?= e($color) ?> mb-3">
                        <div class="small text-uppercase fw-semibold text-muted mb-2"><i class="bi <?= e($icon) ?> me-1 attention-icon"></i><?= e($title) ?></div>
                        <ul class="list-unstyled mb-0">
                            <?php foreach ($rows as $r): [$name, $detail, $action, $href] = $row($r); ?>
                                <li class="attention-item">
                                    <div class="text-truncate">
                                        <div class="fw-semibold small text-truncate"><?= e($name) ?></div>
                                        <div class="small text-muted"><?= e($detail) ?></div>
                                    </div>
                                    <a href="<?= e(url($href)) ?>" class="btn btn-sm btn-outline-secondary"><?= e($action) ?></a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
