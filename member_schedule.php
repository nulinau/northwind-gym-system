<?php
/**
 * Member page: class schedule + booking (FR_3.3, FR_3.4, FR_5.5, Bookings module).
 *   member_schedule.php                  all upcoming sessions, soonest first
 *   member_schedule.php?date=2026-11-24  one day only
 * Booking rules live in book_session() (includes/schedules.php), shared with staff booking on class_roster.php.
 * Members can cancel any time before the class starts, and re-book after cancelling.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$member   = require_member();
$memberId = (int) $member['id'];
$now      = date('Y-m-d H:i:s');
$today    = date('Y-m-d');
$date     = is_string($_GET['date'] ?? null) && is_valid_date($_GET['date']) && $_GET['date'] >= $today ? $_GET['date'] : '';

// Optional ?trainer=3 filter (from the Trainers page). Only active trainers; otherwise ignored.
$trainer = null;
if ((int) ($_GET['trainer'] ?? 0) > 0) {
    $stmt = db()->prepare("SELECT id, full_name, photo FROM trainers WHERE id = ? AND status = 'active'");
    $stmt->execute([(int) $_GET['trainer']]);
    $trainer = $stmt->fetch() ?: null;
}
/** This page's URL with the current filters, changed by $change (null/'' removes a filter). */
$pageUrl = fn (array $change = []) => 'member_schedule.php' . (($q = http_build_query(array_filter(
    array_merge(['date' => $date, 'trainer' => $trainer['id'] ?? null], $change)
))) ? '?' . $q : '');
$back = $pageUrl();

if (is_post()) {
    $sessionId = (int) ($_POST['schedule_id'] ?? 0);
    $action    = post_string('action');
    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
    } elseif ($action === 'book') {
        $error = book_session($memberId, $member['membership_end'], $sessionId);   // includes/schedules.php
        set_flash($error ? 'danger' : 'success', $error ?? 'Booked! See you in class.');
    } elseif ($action === 'cancel') {
        set_flash(...(cancel_booking($memberId, $sessionId)
            ? ['success', 'Booking cancelled. Your spot is free for someone else.']
            : ['warning', 'That booking can no longer be cancelled (the class may have started).']));
    }
    redirect($back);
}

// ---- Sessions that haven't started yet ----
$where  = ['TIMESTAMP(s.schedule_date, s.start_time) > ?'];
$params = [$memberId, $now];
if ($date !== '') {
    $where[]  = 's.schedule_date = ?';
    $params[] = $date;
}
if ($trainer) {
    $where[]  = 's.trainer_id = ?';
    $params[] = $trainer['id'];
}
// ponytail: next 100 sessions; add paging or a "load more" if the timetable gets that busy.
$stmt = db()->prepare(
    'SELECT s.id, s.schedule_date, s.start_time, s.end_time, s.room, s.capacity, s.status,
            c.class_name, c.description,
            t.full_name AS trainer_name, t.photo AS trainer_photo, t.specialization,
            ' . SPOTS_TAKEN_SQL . " AS taken,
            COALESCE(MAX(b.member_id = ? AND b.status = 'booked'), 0) AS mine
       FROM class_schedules s
       JOIN fitness_classes c ON c.id = s.class_id
       LEFT JOIN trainers t   ON t.id = s.trainer_id
       LEFT JOIN bookings b   ON b.schedule_id = s.id
      WHERE " . implode(' AND ', $where) . '
      GROUP BY s.id
      ORDER BY s.schedule_date, s.start_time
      LIMIT 100'
);
$stmt->execute($params);
$byDay = [];
foreach ($stmt->fetchAll() as $s) {
    $byDay[$s['schedule_date']][] = $s;
}

$membershipEnd = $member['membership_end'];
$hasMembership = $membershipEnd && $membershipEnd >= $today;
$dayLabel = fn (string $d) => $d === $today ? 'Today' : ($d === date('Y-m-d', strtotime('+1 day')) ? 'Tomorrow' : date('D j M', strtotime($d)));

$pageTitle = 'Classes';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <div>
        <h1 class="h3 mb-1">Class Schedule</h1>
        <p class="text-muted mb-0">Book your spot. You can cancel any time before the class starts.</p>
    </div>
    <form method="get" class="d-flex gap-2">
        <?php if ($trainer): ?><input type="hidden" name="trainer" value="<?= (int) $trainer['id'] ?>"><?php endif; ?>
        <input type="date" class="form-control" name="date" value="<?= e($date) ?>" min="<?= e($today) ?>" aria-label="Choose a date">
        <button class="btn btn-member">Go</button>
    </form>
</div>

<?php if (!$hasMembership): ?>
    <div class="alert alert-warning">
        <i class="bi bi-info-circle me-1"></i>You need an active membership to book classes.
        <a href="<?= e(url('member_plans.php')) ?>" class="alert-link">Request a plan</a> and pay at the front desk.
    </div>
<?php endif; ?>

<?php if ($trainer): ?>
    <div class="d-flex align-items-center gap-2 mb-3">
        <?= trainer_avatar($trainer, 32) ?>
        <span>Showing <strong><?= e($trainer['full_name']) ?></strong>'s classes</span>
        <a href="<?= e(url($pageUrl(['trainer' => null]))) ?>" class="btn btn-sm btn-outline-secondary ms-1"><i class="bi bi-x-lg me-1"></i>All trainers</a>
    </div>
<?php endif; ?>

<!-- Quick day picker: all upcoming, then the next 7 days -->
<div class="d-flex flex-nowrap gap-2 overflow-auto pb-2 mb-3 m-sticky-days">
    <a href="<?= e(url($pageUrl(['date' => null]))) ?>" class="btn btn-sm text-nowrap <?= $date === '' ? 'btn-member' : 'btn-outline-secondary' ?>">All upcoming</a>
    <?php for ($i = 0; $i < 7; $i++): $d = date('Y-m-d', strtotime("+$i days")); ?>
        <a href="<?= e(url($pageUrl(['date' => $d]))) ?>"
           class="btn btn-sm text-nowrap <?= $date === $d ? 'btn-member' : 'btn-outline-secondary' ?>"><?= e($dayLabel($d)) ?></a>
    <?php endfor; ?>
</div>

<?php if (!$byDay): ?>
    <div class="card border-0 shadow-sm member-card">
        <div class="card-body text-center py-5">
            <i class="bi bi-calendar-x display-6 text-muted"></i>
            <p class="mt-2 mb-0">No classes <?= $trainer ? 'with ' . e($trainer['full_name']) . ' ' : '' ?><?= $date !== '' ? 'on ' . e($dayLabel($date)) : 'coming up' ?> yet. Check another day.</p>
        </div>
    </div>
<?php endif; ?>

<?php foreach ($byDay as $day => $sessions): ?>
    <h2 class="h6 text-uppercase text-muted mt-4 mb-2"><?= e($dayLabel($day)) ?> <span class="fw-normal">· <?= e(date('l, j F', strtotime($day))) ?></span></h2>
    <div class="row g-3">
        <?php foreach ($sessions as $s):
            $taken     = (int) $s['taken'];
            $capacity  = (int) $s['capacity'];
            $left      = max(0, $capacity - $taken);
            $cancelled = $s['status'] === 'cancelled';
            $mine      = (bool) $s['mine'];
            $covered   = $membershipEnd && $membershipEnd >= $s['schedule_date']; ?>
            <div class="col-md-6 col-xl-4">
                <div class="card member-card h-100 shadow-sm <?= $mine ? 'border-2 border-success' : 'border-0' ?> <?= $cancelled ? 'opacity-50' : '' ?>">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-start mb-1">
                            <div class="fw-semibold member-accent"><?= e(hm($s['start_time'])) ?>–<?= e(hm($s['end_time'])) ?></div>
                            <?php if ($cancelled): ?>
                                <span class="badge text-bg-secondary">Cancelled</span>
                            <?php elseif ($mine): ?>
                                <span class="badge text-bg-success"><i class="bi bi-check2 me-1"></i>Booked</span>
                            <?php elseif ($left === 0): ?>
                                <span class="badge text-bg-danger">Full</span>
                            <?php endif; ?>
                        </div>
                        <h3 class="h5 mb-1"><?= e($s['class_name']) ?></h3>
                        <?php if ($s['room']): ?><div class="small text-muted mb-2"><i class="bi bi-geo-alt me-1"></i><?= e($s['room']) ?></div><?php endif; ?>
                        <?php if ($s['description']): ?>
                            <p class="small text-muted mb-2"><?= e(mb_strimwidth($s['description'], 0, 110, '…')) ?></p>
                        <?php endif; ?>

                        <div class="d-flex align-items-center gap-2 mb-3">
                            <?php if ($s['trainer_name']): ?>
                                <?= trainer_avatar(['full_name' => $s['trainer_name'], 'photo' => $s['trainer_photo']], 40) ?>
                                <div class="small">
                                    <div class="fw-semibold"><?= e($s['trainer_name']) ?></div>
                                    <div class="text-muted"><?= e($s['specialization'] ?: 'Trainer') ?></div>
                                </div>
                            <?php else: ?>
                                <span class="small text-muted"><i class="bi bi-person-badge me-1"></i>Trainer to be announced</span>
                            <?php endif; ?>
                        </div>

                        <div class="mt-auto">
                            <?php if (!$cancelled): ?>
                                <div class="d-flex justify-content-between small mb-1">
                                    <span><?= $taken ?> / <?= $capacity ?> booked</span>
                                    <span class="<?= $left === 0 ? 'text-danger' : ($left <= 3 ? 'text-warning-emphasis' : 'text-muted') ?>">
                                        <?= $left === 0 ? 'No spots left' : ($left === 1 ? '1 spot left' : "$left spots left") ?>
                                    </span>
                                </div>
                                <div class="progress mb-3" style="height: 6px" role="progressbar" aria-label="Spots booked"
                                     aria-valuenow="<?= $taken ?>" aria-valuemin="0" aria-valuemax="<?= $capacity ?>">
                                    <div class="progress-bar <?= $left === 0 ? 'bg-danger' : 'bg-success' ?>" style="width: <?= min(100, (int) round($taken / $capacity * 100)) ?>%"></div>
                                </div>
                            <?php endif; ?>

                            <?php if ($cancelled): ?>
                                <button class="btn btn-outline-secondary w-100" disabled>Cancelled by the gym</button>
                            <?php elseif ($mine): ?>
                                <form method="post" class="m-0" onsubmit="return confirm(<?= e(json_encode("Cancel your booking for {$s['class_name']}?")) ?>)">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="cancel">
                                    <input type="hidden" name="schedule_id" value="<?= (int) $s['id'] ?>">
                                    <button class="btn btn-outline-danger w-100"><i class="bi bi-x-circle me-1"></i>Cancel booking</button>
                                </form>
                            <?php elseif ($left === 0): ?>
                                <button class="btn btn-secondary w-100" disabled>Full</button>
                            <?php elseif (!$covered): ?>
                                <button class="btn btn-outline-secondary w-100" disabled title="Your membership doesn't cover this date">
                                    <i class="bi bi-lock me-1"></i><?= $hasMembership ? 'After your membership ends' : 'Membership needed' ?>
                                </button>
                            <?php else: ?>
                                <form method="post" class="m-0">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="book">
                                    <input type="hidden" name="schedule_id" value="<?= (int) $s['id'] ?>">
                                    <button class="btn btn-lime w-100"><i class="bi bi-calendar-plus me-1"></i>Book</button>
                                </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endforeach; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
