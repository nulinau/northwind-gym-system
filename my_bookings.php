<?php
/**
 * Member page: own bookings (FR_4.4).
 *   my_bookings.php               upcoming (booked, not finished), soonest first - with Cancel (FR_4.3)
 *   my_bookings.php?view=history  finished or cancelled bookings, newest first, with the outcome
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$member   = require_member();
$memberId = (int) $member['id'];
$view     = ($_GET['view'] ?? '') === 'history' ? 'history' : 'upcoming';
$now      = date('Y-m-d H:i:s');

if (is_post()) {
    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
    } else {
        set_flash(...(cancel_booking($memberId, (int) ($_POST['schedule_id'] ?? 0))
            ? ['success', 'Booking cancelled. Your spot is free for someone else.']
            : ['warning', 'That booking can no longer be cancelled (the class may have started).']));
    }
    redirect('my_bookings.php');
}

// "Upcoming" = still booked, session not cancelled and not finished. Everything else is history.
$upcomingSql = "b.status = 'booked' AND s.status = 'scheduled' AND TIMESTAMP(s.schedule_date, s.end_time) >= ?";

// ponytail: 100 rows per tab; add paging when a member's history gets longer than that.
$stmt = db()->prepare(
    "SELECT b.status, b.booked_at, s.id AS schedule_id, s.schedule_date, s.start_time, s.end_time, s.room,
            s.status AS session_status, c.class_name,
            t.full_name AS trainer_name, t.photo AS trainer_photo, t.specialization
       FROM bookings b
       JOIN class_schedules s ON s.id = b.schedule_id
       JOIN fitness_classes c ON c.id = s.class_id
       LEFT JOIN trainers t   ON t.id = s.trainer_id
      WHERE b.member_id = ? AND " . ($view === 'upcoming' ? $upcomingSql : "NOT ($upcomingSql)") . '
      ORDER BY s.schedule_date ' . ($view === 'upcoming' ? 'ASC' : 'DESC') . ', s.start_time ' . ($view === 'upcoming' ? 'ASC' : 'DESC') . '
      LIMIT 100'
);
$stmt->execute([$memberId, $now]);
$bookings = $stmt->fetchAll();

$stats = db()->prepare(
    "SELECT SUM(b.status = 'attended') AS attended, SUM(b.status = 'no_show') AS no_show,
            SUM($upcomingSql) AS upcoming
       FROM bookings b JOIN class_schedules s ON s.id = b.schedule_id
      WHERE b.member_id = ?"
);
$stats->execute([$now, $memberId]);
$stats = array_map('intval', $stats->fetch());

$pageTitle = 'My Sessions';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <div>
        <h1 class="h3 mb-1">My Sessions</h1>
        <p class="text-muted mb-0">Cancel any time before the class starts.</p>
    </div>
    <a href="<?= e(url('member_schedule.php')) ?>" class="btn btn-member"><i class="bi bi-calendar-plus me-1"></i>Book a Class</a>
</div>

<div class="row g-3 mb-4">
    <?php foreach ([['Upcoming', $stats['upcoming'], 'bi-calendar-check', 'member-accent'],
                    ['Attended', $stats['attended'], 'bi-trophy', 'text-success'],
                    ['No-shows', $stats['no_show'], 'bi-person-x', 'text-danger']] as [$label, $count, $icon, $color]): ?>
        <div class="col-4">
            <div class="card border-0 shadow-sm member-card text-center h-100">
                <div class="card-body py-3">
                    <i class="bi <?= e($icon) ?> fs-4 <?= e($color) ?>"></i>
                    <div class="display-font m-stat-num mt-1"><?= $count ?></div>
                    <div class="m-stat-label"><?= e($label) ?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<ul class="nav nav-pills mb-3">
    <li class="nav-item"><a class="nav-link <?= $view === 'upcoming' ? 'active member-pill' : 'text-body' ?>" href="<?= e(url('my_bookings.php')) ?>">Upcoming</a></li>
    <li class="nav-item"><a class="nav-link <?= $view === 'history' ? 'active member-pill' : 'text-body' ?>" href="<?= e(url('my_bookings.php?view=history')) ?>">History</a></li>
</ul>

<div class="card border-0 shadow-sm member-card">
    <ul class="list-group list-group-flush">
        <?php if (!$bookings): ?>
            <li class="list-group-item text-center text-muted py-5">
                <?= $view === 'upcoming'
                    ? 'No upcoming bookings. <a href="' . e(url('member_schedule.php')) . '" class="member-accent">Find a class</a>.'
                    : 'No past bookings yet.' ?>
            </li>
        <?php endif; ?>
        <?php foreach ($bookings as $b):
            $canCancel = $view === 'upcoming' && !session_started($b);
            [$label, $color, $icon] = booking_result($b); ?>
            <li class="list-group-item py-3">
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <div class="m-mini-date" style="flex-basis: 3.5rem">
                        <div><?= e(date('M', strtotime($b['schedule_date']))) ?></div>
                        <strong><?= e(date('j', strtotime($b['schedule_date']))) ?></strong>
                        <div><?= e(date('D', strtotime($b['schedule_date']))) ?></div>
                    </div>
                    <div class="flex-grow-1">
                        <div class="fw-semibold"><?= e($b['class_name']) ?></div>
                        <div class="small text-muted">
                            <i class="bi bi-clock me-1"></i><?= e(hm($b['start_time'])) ?>–<?= e(hm($b['end_time'])) ?>
                            <?php if ($b['room']): ?> · <i class="bi bi-geo-alt me-1"></i><?= e($b['room']) ?><?php endif; ?>
                        </div>
                        <div class="d-flex align-items-center gap-2 mt-1 small">
                            <?php if ($b['trainer_name']): ?>
                                <?= trainer_avatar(['full_name' => $b['trainer_name'], 'photo' => $b['trainer_photo']], 24) ?>
                                <span><?= e($b['trainer_name']) ?></span>
                            <?php else: ?>
                                <span class="text-muted">Trainer to be announced</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="text-end">
                        <?php if ($view === 'upcoming'): ?>
                            <?php if ($canCancel): ?>
                                <form method="post" class="m-0" onsubmit="return confirm(<?= e(json_encode("Cancel your booking for {$b['class_name']}?")) ?>)">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="schedule_id" value="<?= (int) $b['schedule_id'] ?>">
                                    <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Cancel</button>
                                </form>
                            <?php else: ?>
                                <span class="badge text-bg-info">In progress</span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="badge text-bg-<?= e($color) ?> <?= $color === 'light' ? 'border' : '' ?>"><i class="bi <?= e($icon) ?> me-1"></i><?= e($label) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
