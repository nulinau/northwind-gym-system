<?php
/**
 * Staff page (FR_1.4 view): one member - contact details, emergency contact, membership,
 * booking summary and recent bookings.   member_view.php?id=5
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id   = (int) ($_GET['id'] ?? 0);
$stmt = db()->prepare(
    'SELECT m.*, p.plan_name FROM members m LEFT JOIN membership_plans p ON p.id = m.plan_id WHERE m.id = ?'
);
$stmt->execute([$id]);
$m = $stmt->fetch();
if (!$m) {
    set_flash('danger', 'Member not found.');
    redirect('members.php');
}

$now = date('Y-m-d H:i:s');
$stats = db()->prepare(
    "SELECT SUM(b.status = 'attended') AS attended, SUM(b.status = 'no_show') AS no_show,
            SUM(b.status = 'booked' AND s.status = 'scheduled' AND TIMESTAMP(s.schedule_date, s.end_time) >= ?) AS upcoming
       FROM bookings b JOIN class_schedules s ON s.id = b.schedule_id
      WHERE b.member_id = ?"
);
$stats->execute([$now, $id]);
$stats = array_map('intval', $stats->fetch());

$recent = db()->prepare(
    "SELECT b.status, s.id AS schedule_id, s.schedule_date, s.start_time, s.end_time, s.status AS session_status, c.class_name
       FROM bookings b
       JOIN class_schedules s ON s.id = b.schedule_id
       JOIN fitness_classes c ON c.id = s.class_id
      WHERE b.member_id = ?
      ORDER BY s.schedule_date DESC, s.start_time DESC
      LIMIT 10"
);
$recent->execute([$id]);
$recent = $recent->fetchAll();

$pending = db()->prepare("SELECT p.plan_name FROM membership_requests r JOIN membership_plans p ON p.id = r.plan_id
                           WHERE r.member_id = ? AND r.status = 'pending'");
$pending->execute([$id]);
$pending = $pending->fetchColumn();

[$badgeText, $badgeColor] = membership_badge($m['membership_end']);
$active    = $m['status'] === 'active';
$fmt       = fn (?string $d) => $d ? date('j M Y', strtotime($d)) : '—';
$genders   = gender_options();

$pageTitle = $m['full_name'];
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('members.php')) ?>">Members</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= e($m['member_code']) ?></li>
    </ol>
</nav>

<div class="d-flex flex-wrap justify-content-between align-items-start mb-3 gap-2">
    <div>
        <h1 class="h3 mb-1"><?= e($m['full_name']) ?></h1>
        <span class="text-muted me-2"><?= e($m['member_code']) ?> · @<?= e($m['username']) ?></span>
        <?php if (!$active): ?><span class="badge text-bg-secondary">Deactivated</span><?php endif; ?>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="<?= e(url('member_form.php?id=' . $id)) ?>" class="btn btn-outline-primary"><i class="bi bi-pencil me-1"></i>Edit</a>
        <a href="<?= e(url('membership.php?id=' . $id)) ?>" class="btn btn-outline-primary"><i class="bi bi-card-checklist me-1"></i>Membership</a>
        <!-- Deactivate / activate is handled by members.php (also cancels upcoming bookings and plan requests). -->
        <form method="post" action="<?= e(url('members.php')) ?>"
              <?= $active ? 'onsubmit="return confirm(' . e(json_encode("Deactivate {$m['full_name']}? They will not be able to log in, and their upcoming bookings will be cancelled.")) . ')"' : '' ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="member_id" value="<?= $id ?>">
            <input type="hidden" name="new_status" value="<?= $active ? 'inactive' : 'active' ?>">
            <?php if ($active): ?>
                <button class="btn btn-outline-danger"><i class="bi bi-person-x me-1"></i>Deactivate</button>
            <?php else: ?>
                <button class="btn btn-outline-success"><i class="bi bi-person-check me-1"></i>Activate</button>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php if ($pending): ?>
    <div class="alert alert-info py-2">
        <i class="bi bi-hourglass-split me-1"></i>Pending plan request: <strong><?= e($pending) ?></strong>.
        <a href="<?= e(url('membership.php?id=' . $id)) ?>" class="alert-link">Review</a>
    </div>
<?php endif; ?>

<div class="row g-4 mb-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h6 text-muted mb-3">Contact</h2>
                <dl class="row small mb-0">
                    <dt class="col-5 fw-normal text-muted">Email</dt><dd class="col-7 text-break"><?= e($m['email']) ?></dd>
                    <dt class="col-5 fw-normal text-muted">Phone</dt><dd class="col-7"><?= e($m['phone'] ?: '—') ?></dd>
                    <dt class="col-5 fw-normal text-muted">Gender</dt><dd class="col-7"><?= e($m['gender'] ? $genders[$m['gender']] : '—') ?></dd>
                    <dt class="col-5 fw-normal text-muted">Date of birth</dt><dd class="col-7"><?= e($fmt($m['date_of_birth'])) ?></dd>
                    <dt class="col-5 fw-normal text-muted">Address</dt><dd class="col-7"><?= e($m['address'] ?: '—') ?></dd>
                    <dt class="col-5 fw-normal text-muted">Member since</dt><dd class="col-7 mb-0"><?= e($fmt($m['created_at'])) ?></dd>
                </dl>
                <h2 class="h6 text-muted mt-4 mb-3"><i class="bi bi-heart-pulse me-1"></i>Emergency contact</h2>
                <dl class="row small mb-0">
                    <dt class="col-5 fw-normal text-muted">Name</dt><dd class="col-7"><?= e($m['emergency_contact_name'] ?: '—') ?></dd>
                    <dt class="col-5 fw-normal text-muted">Phone</dt><dd class="col-7 mb-0"><?= e($m['emergency_contact_phone'] ?: '—') ?></dd>
                </dl>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <h2 class="h6 text-muted mb-0">Membership</h2>
                    <span class="badge text-bg-<?= e($badgeColor) ?>"><?= e($badgeText) ?></span>
                </div>
                <dl class="row small mb-0">
                    <dt class="col-5 fw-normal text-muted">Plan</dt><dd class="col-7"><?= e($m['plan_name'] ?? '—') ?></dd>
                    <dt class="col-5 fw-normal text-muted">Start date</dt><dd class="col-7"><?= e($fmt($m['membership_start'])) ?></dd>
                    <dt class="col-5 fw-normal text-muted">Expiry date</dt><dd class="col-7 mb-0"><?= e($fmt($m['membership_end'])) ?></dd>
                </dl>
                <a href="<?= e(url('membership.php?id=' . $id)) ?>" class="btn btn-sm btn-outline-primary w-100 mt-3">Assign / renew · history</a>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h6 text-muted mb-3">Classes</h2>
                <div class="row text-center g-2">
                    <?php foreach ([['Upcoming', $stats['upcoming'], 'primary'], ['Attended', $stats['attended'], 'success'], ['No-shows', $stats['no_show'], 'danger']] as [$label, $n, $color]): ?>
                        <div class="col-4">
                            <div class="fs-4 fw-semibold text-<?= $color ?>"><?= $n ?></div>
                            <div class="small text-muted"><?= $label ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body pb-0"><h2 class="h5 mb-3"><i class="bi bi-ticket-perforated me-1"></i>Recent bookings</h2></div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead class="table-light"><tr><th>Date &amp; time</th><th>Class</th><th>Result</th><th class="text-end"></th></tr></thead>
            <tbody>
            <?php if (!$recent): ?>
                <tr><td colspan="4" class="text-center text-muted py-4">No bookings yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($recent as $b):
                $future = $b['session_status'] === 'scheduled' && $b['status'] === 'booked' && $b['schedule_date'] . ' ' . $b['end_time'] >= $now;
                [$label, $color] = $future ? ['Booked', 'primary'] : booking_result($b); ?>
                <tr>
                    <td class="text-nowrap small"><?= e(date('D, j M Y', strtotime($b['schedule_date']))) ?> · <?= e(hm($b['start_time'])) ?></td>
                    <td><?= e($b['class_name']) ?></td>
                    <td><span class="badge text-bg-<?= e($color) ?> <?= $color === 'light' ? 'border' : '' ?>"><?= e($label) ?></span></td>
                    <td class="text-end"><a href="<?= e(url('class_roster.php?id=' . $b['schedule_id'])) ?>" class="btn btn-sm btn-outline-secondary">Roster</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
