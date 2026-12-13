<?php
/**
 * Member home page (where members land after login), styled like a fitness app:
 * membership pass with a days-left ring, this-week strip, next class "ticket" with countdown,
 * quick actions, motivation (classes this month + weekly streak), other upcoming bookings,
 * and notices (pending plan request, class cancelled by the gym).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$member = require_member();
$now    = date('Y-m-d H:i:s');
$id     = (int) $member['id'];
$today  = date('Y-m-d');

if (is_post()) {        // Cancel from the next-class ticket or the upcoming list (FR_4.3)
    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
    } else {
        set_flash(...(cancel_booking($id, (int) ($_POST['schedule_id'] ?? 0))
            ? ['success', 'Booking cancelled. Your spot is free for someone else.']
            : ['warning', 'That booking can no longer be cancelled (the class may have started).']));
    }
    redirect('home.php');
}

// ---- Membership pass ----
[$badgeText, $badgeColor] = membership_badge($member['membership_end']);
$end      = $member['membership_end'] ? new DateTimeImmutable($member['membership_end']) : null;
$daysLeft = $end ? (int) (new DateTimeImmutable('today'))->diff($end)->format('%r%a') : null;   // negative once expired
$canBook  = $daysLeft !== null && $daysLeft >= 0;
$percentLeft = 0;
if ($canBook && $member['membership_start']) {
    $total       = (new DateTimeImmutable($member['membership_start']))->diff($end)->days + 1;
    $percentLeft = max(0, min(100, (int) round(($daysLeft + 1) / $total * 100)));
}
$passState = $daysLeft === null ? 'none' : ($daysLeft < 0 ? 'expired' : ($badgeColor === 'warning' ? 'expiring' : 'active'));

// ---- Upcoming booked classes (soonest first; the first one is the "next class" ticket) ----
$stmt = db()->prepare(
    "SELECT s.id AS schedule_id, s.schedule_date, s.start_time, s.end_time, s.room, c.class_name,
            t.full_name AS trainer_name, t.photo AS trainer_photo, t.specialization
       FROM bookings b
       JOIN class_schedules s ON s.id = b.schedule_id
       JOIN fitness_classes c ON c.id = s.class_id
       LEFT JOIN trainers t   ON t.id = s.trainer_id
      WHERE b.member_id = ? AND b.status = 'booked' AND s.status = 'scheduled'
        AND TIMESTAMP(s.schedule_date, s.end_time) >= ?
      ORDER BY s.schedule_date, s.start_time
      LIMIT 4"
);
$stmt->execute([$id, $now]);
$upcoming = $stmt->fetchAll();
$next     = array_shift($upcoming);

// ---- This week (Mon-Sun): which days have a booked or attended class ----
$monday = (new DateTimeImmutable($today))->modify('monday this week');
$stmt = db()->prepare(
    "SELECT s.schedule_date, MAX(b.status = 'attended') AS attended
       FROM bookings b JOIN class_schedules s ON s.id = b.schedule_id
      WHERE b.member_id = ? AND b.status IN ('booked','attended') AND s.status = 'scheduled'
        AND s.schedule_date BETWEEN ? AND ?
      GROUP BY s.schedule_date"
);
$stmt->execute([$id, $monday->format('Y-m-d'), $monday->modify('+6 days')->format('Y-m-d')]);
$weekDays = array_column($stmt->fetchAll(), 'attended', 'schedule_date');

// ---- Motivation: attended this month + weekly streak ----
$stmt = db()->prepare(
    "SELECT s.schedule_date FROM bookings b JOIN class_schedules s ON s.id = b.schedule_id
      WHERE b.member_id = ? AND b.status = 'attended' AND s.schedule_date >= ?"
);
$stmt->execute([$id, date('Y-m-d', strtotime('-1 year'))]);    // ponytail: streak looks back 1 year max
$attendedDates = $stmt->fetchAll(PDO::FETCH_COLUMN);
$thisMonth = count(array_filter($attendedDates, fn ($d) => substr($d, 0, 7) === date('Y-m')));
$streak    = weekly_streak($attendedDates, $today);

// ---- Notices ----
$stmt = db()->prepare(
    "SELECT s.schedule_date, s.start_time, c.class_name
       FROM bookings b
       JOIN class_schedules s ON s.id = b.schedule_id
       JOIN fitness_classes c ON c.id = s.class_id
      WHERE b.member_id = ? AND s.status = 'cancelled' AND TIMESTAMP(s.schedule_date, s.start_time) > ?
      ORDER BY s.schedule_date, s.start_time
      LIMIT 3"
);
$stmt->execute([$id, $now]);
$gymCancelled = $stmt->fetchAll();

$stmt = db()->prepare(
    "SELECT p.plan_name, p.price FROM membership_requests r JOIN membership_plans p ON p.id = r.plan_id
      WHERE r.member_id = ? AND r.status = 'pending'"
);
$stmt->execute([$id]);
$pendingPlan = $stmt->fetch() ?: null;

$hour      = (int) date('G');
$greeting  = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
$firstName = explode(' ', trim($member['full_name']))[0];
$ringC     = 2 * M_PI * 42;                                   // SVG ring circumference (r = 42)

$pageTitle = 'Home';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-3">
    <h1 class="display-font m-greeting mb-0"><?= e($greeting) ?>, <?= e($firstName) ?> 💪</h1>
    <div class="text-muted small"><?= e(date('l, j F')) ?></div>
</div>

<?php if ($pendingPlan): ?>
    <div class="alert alert-info m-alert d-flex align-items-center gap-2">
        <i class="bi bi-hourglass-split"></i>
        <div>Your request for <strong><?= e($pendingPlan['plan_name']) ?></strong> is pending.
            Pay <?= e(format_rm($pendingPlan['price'])) ?> at the front desk to activate it.
            <a href="<?= e(url('member_plans.php')) ?>" class="alert-link">View request</a></div>
    </div>
<?php endif; ?>
<?php foreach ($gymCancelled as $c): ?>
    <div class="alert alert-warning m-alert d-flex align-items-center gap-2">
        <i class="bi bi-exclamation-triangle-fill"></i>
        <div>The gym cancelled <strong><?= e($c['class_name']) ?></strong> on <?= e(date('D j M', strtotime($c['schedule_date']))) ?> at <?= e(hm($c['start_time'])) ?>. Your booking was cancelled, so you don't need to do anything.</div>
    </div>
<?php endforeach; ?>

<div class="row g-3 mb-3">
    <!-- Membership pass -->
    <div class="col-lg-6">
        <div class="m-pass m-pass-<?= e($passState) ?> h-100">
            <div class="d-flex align-items-center gap-4">
                <?php if ($passState === 'active' || $passState === 'expiring'): ?>
                    <svg class="m-ring flex-shrink-0" viewBox="0 0 100 100" role="img"
                         aria-label="<?= $daysLeft ?> days of membership left">
                        <circle cx="50" cy="50" r="42" class="m-ring-track"/>
                        <circle cx="50" cy="50" r="42" class="m-ring-fill"
                                stroke-dasharray="<?= round($ringC, 1) ?>"
                                stroke-dashoffset="<?= round($ringC * (1 - $percentLeft / 100), 1) ?>"/>
                        <text x="50" y="52" class="m-ring-number"><?= $daysLeft === 0 ? '!' : $daysLeft ?></text>
                        <text x="50" y="70" class="m-ring-label"><?= $daysLeft === 0 ? 'last day' : ($daysLeft === 1 ? 'day left' : 'days left') ?></text>
                    </svg>
                <?php else: ?>
                    <div class="m-ring-empty flex-shrink-0"><i class="bi <?= $passState === 'expired' ? 'bi-x-lg' : 'bi-plus-lg' ?>"></i></div>
                <?php endif; ?>
                <div class="min-w-0">
                    <div class="m-pass-label">Membership pass</div>
                    <div class="display-font m-pass-plan"><?= e($member['plan_name'] ?? 'No active plan') ?></div>
                    <div class="small opacity-75"><?= e($member['member_code']) ?> · <?= e($member['full_name']) ?></div>
                    <div class="small mt-1">
                        <?php if ($passState === 'none'): ?>
                            Choose a plan to start booking classes.
                        <?php elseif ($passState === 'expired'): ?>
                            Expired on <?= e($end->format('j M Y')) ?>
                        <?php else: ?>
                            Valid until <strong><?= e($end->format('j M Y')) ?></strong>
                        <?php endif; ?>
                    </div>
                    <?php if ($canBook):
                        // Live countdown to the moment the pass runs out (midnight after the last valid day).
                        // The server fills in the first values; app.js then ticks it every second.
                        $endsAt = $end->modify('+1 day');
                        $left   = max(0, $endsAt->getTimestamp() - time()); ?>
                        <div class="m-live" role="timer" data-ends="<?= e($endsAt->format(DATE_ATOM)) ?>"
                             aria-label="Time left on your membership">
                            <?php foreach ([['d', intdiv($left, 86400), 'days'], ['h', intdiv($left, 3600) % 24, 'hrs'],
                                            ['m', intdiv($left, 60) % 60, 'min'], ['s', $left % 60, 'sec']] as [$unit, $value, $name]): ?>
                                <div><b data-unit="<?= $unit ?>"><?= $unit === 'd' ? $value : sprintf('%02d', $value) ?></b><span><?= $name ?></span></div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($passState !== 'active'): ?>
                        <a href="<?= e(url('member_plans.php')) ?>" class="btn btn-lime btn-sm rounded-pill mt-2 px-3">
                            <?= $passState === 'none' ? 'Choose a plan' : 'Renew now' ?> <i class="bi bi-arrow-right"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- This week + motivation -->
    <div class="col-lg-6">
        <div class="card m-card h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="m-section-title mb-0">This week</h2>
                    <a href="<?= e(url('member_schedule.php')) ?>" class="small member-accent text-decoration-none">Find a class <i class="bi bi-arrow-right"></i></a>
                </div>
                <div class="m-week mb-3">
                    <?php for ($i = 0; $i < 7; $i++):
                        $d     = $monday->modify("+$i days");
                        $ymd   = $d->format('Y-m-d');
                        $state = !isset($weekDays[$ymd]) ? '' : ($weekDays[$ymd] ? 'is-attended' : 'is-booked');
                        $cls   = trim(($ymd === $today ? 'is-today ' : '') . ($ymd < $today ? 'is-past ' : '') . $state);
                        $label = $d->format('l j M') . ($state === 'is-attended' ? ', attended' : ($state === 'is-booked' ? ', class booked' : '')); ?>
                        <?php if ($ymd >= $today): ?>
                            <a href="<?= e(url('member_schedule.php?date=' . $ymd)) ?>" class="m-day <?= e($cls) ?>" aria-label="<?= e($label) ?>">
                        <?php else: ?>
                            <span class="m-day <?= e($cls) ?>" aria-label="<?= e($label) ?>">
                        <?php endif; ?>
                            <span class="m-day-name"><?= e($d->format('D')[0]) ?></span>
                            <span class="m-day-num"><?= e($d->format('j')) ?></span>
                            <span class="m-day-dot"></span>
                        <?= $ymd >= $today ? '</a>' : '</span>' ?>
                    <?php endfor; ?>
                </div>
                <div class="row g-2 text-center">
                    <div class="col-4"><div class="m-stat"><div class="display-font m-stat-num"><?= $thisMonth ?></div><div class="m-stat-label">this month</div></div></div>
                    <div class="col-4"><div class="m-stat"><div class="display-font m-stat-num"><?= $streak ?><?= $streak ? ' 🔥' : '' ?></div><div class="m-stat-label">week streak</div></div></div>
                    <div class="col-4"><div class="m-stat"><div class="display-font m-stat-num"><?= $next ? count($upcoming) + 1 : 0 ?></div><div class="m-stat-label">booked</div></div></div>
                </div>
                <?php if (!$streak && $canBook): ?>
                    <p class="small text-muted text-center mt-2 mb-0">Attend a class this week to start a streak.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Next class ticket -->
<?php if ($next): ?>
    <div class="m-ticket mb-3">
        <div class="m-ticket-stub">
            <div class="m-ticket-month"><?= e(date('M', strtotime($next['schedule_date']))) ?></div>
            <div class="display-font m-ticket-day"><?= e(date('j', strtotime($next['schedule_date']))) ?></div>
            <div class="m-ticket-dow"><?= e(date('D', strtotime($next['schedule_date']))) ?></div>
        </div>
        <div class="m-ticket-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div>
                    <div class="m-section-title mb-1">Your next class</div>
                    <div class="h4 fw-bold mb-1"><?= e($next['class_name']) ?></div>
                    <div class="text-muted small">
                        <i class="bi bi-clock me-1"></i><?= e(hm($next['start_time'])) ?>–<?= e(hm($next['end_time'])) ?>
                        <?php if ($next['room']): ?> · <i class="bi bi-geo-alt me-1"></i><?= e($next['room']) ?><?php endif; ?>
                    </div>
                </div>
                <span class="badge rounded-pill m-countdown"><i class="bi bi-stopwatch me-1"></i><?= e(starts_in($next)) ?></span>
            </div>
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
                <div class="d-flex align-items-center gap-2">
                    <?php if ($next['trainer_name']): ?>
                        <?= trainer_avatar(['full_name' => $next['trainer_name'], 'photo' => $next['trainer_photo']], 40) ?>
                        <div class="small"><div class="fw-semibold">with <?= e($next['trainer_name']) ?></div><div class="text-muted"><?= e($next['specialization'] ?: 'Trainer') ?></div></div>
                    <?php else: ?>
                        <span class="small text-muted"><i class="bi bi-person-badge me-1"></i>Trainer to be announced</span>
                    <?php endif; ?>
                </div>
                <?php if (!session_started($next)): ?>
                    <form method="post" class="m-0" onsubmit="return confirm(<?= e(json_encode("Cancel your booking for {$next['class_name']}?")) ?>)">
                        <?= csrf_field() ?>
                        <input type="hidden" name="schedule_id" value="<?= (int) $next['schedule_id'] ?>">
                        <button class="btn btn-sm btn-outline-danger rounded-pill px-3">Cancel</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php else: ?>
    <div class="card m-card mb-3">
        <div class="card-body d-flex flex-wrap align-items-center gap-3">
            <div class="m-empty-icon"><i class="bi bi-calendar2-heart"></i></div>
            <div class="flex-grow-1">
                <div class="fw-semibold">No classes booked</div>
                <div class="small text-muted"><?= $canBook ? 'Find a class that suits you and book your spot.' : 'An active membership is needed to book classes.' ?></div>
            </div>
            <a href="<?= e(url($canBook ? 'member_schedule.php' : 'member_plans.php')) ?>" class="btn btn-lime rounded-pill px-4">
                <?= $canBook ? 'Book a class' : 'See plans' ?>
            </a>
        </div>
    </div>
<?php endif; ?>

<!-- Quick actions -->
<div class="d-flex flex-wrap gap-2 mb-4">
    <?php if ($next || !$canBook): // the "No classes booked" box above already has this button ?>
        <a href="<?= e(url('member_schedule.php')) ?>" class="btn btn-lime rounded-pill px-3"><i class="bi bi-calendar-plus me-1"></i>Book a class</a>
    <?php endif; ?>
    <a href="<?= e(url('my_bookings.php')) ?>" class="btn m-pill"><i class="bi bi-ticket-perforated me-1"></i>My sessions</a>
    <a href="<?= e(url('member_trainers.php')) ?>" class="btn m-pill"><i class="bi bi-person-badge me-1"></i>Trainers</a>
    <a href="<?= e(url('member_plans.php')) ?>" class="btn m-pill"><i class="bi bi-card-checklist me-1"></i>Plans</a>
</div>

<!-- Later bookings -->
<?php if ($upcoming): ?>
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h2 class="m-section-title mb-0">Also coming up</h2>
        <a href="<?= e(url('my_bookings.php')) ?>" class="small member-accent text-decoration-none">See all <i class="bi bi-arrow-right"></i></a>
    </div>
    <div class="card m-card">
        <ul class="list-group list-group-flush">
            <?php foreach ($upcoming as $b): ?>
                <li class="list-group-item d-flex align-items-center gap-3 py-3">
                    <div class="m-mini-date">
                        <div><?= e(date('D', strtotime($b['schedule_date']))) ?></div>
                        <strong><?= e(date('j', strtotime($b['schedule_date']))) ?></strong>
                    </div>
                    <div class="flex-grow-1 min-w-0">
                        <div class="fw-semibold text-truncate"><?= e($b['class_name']) ?></div>
                        <div class="small text-muted text-truncate"><?= e(hm($b['start_time'])) ?> · <?= e($b['trainer_name'] ?? 'Trainer to be announced') ?><?= $b['room'] ? ' · ' . e($b['room']) : '' ?></div>
                    </div>
                    <?php if (!session_started($b)): ?>
                        <form method="post" class="m-0" onsubmit="return confirm(<?= e(json_encode("Cancel your booking for {$b['class_name']}?")) ?>)">
                            <?= csrf_field() ?>
                            <input type="hidden" name="schedule_id" value="<?= (int) $b['schedule_id'] ?>">
                            <button class="btn btn-sm btn-link text-danger text-decoration-none">Cancel</button>
                        </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
