<?php
/**
 * Staff page: members booked into one class session, and attendance marking.
 *   class_roster.php?id=12
 * Attendance can be marked once the class has started. Staff see only
 * member code / name / username - no personal details.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id   = (int) ($_GET['id'] ?? 0);
$stmt = db()->prepare(
    'SELECT s.*, c.class_name, t.full_name AS trainer_name
       FROM class_schedules s
       JOIN fitness_classes c ON c.id = s.class_id
       LEFT JOIN trainers t   ON t.id = s.trainer_id
      WHERE s.id = ?'
);
$stmt->execute([$id]);
$session = $stmt->fetch();
if (!$session) {
    set_flash('danger', 'Class session not found.');
    redirect('bookings.php');
}

$started   = $session['schedule_date'] . ' ' . $session['start_time'] <= date('Y-m-d H:i:s');
$cancelled = $session['status'] === 'cancelled';
$canMark   = $started && !$cancelled;
$canEdit   = !$started && !$cancelled;        // staff can add / remove bookings until the class starts

// ---- Add / remove a booking (front desk, phone bookings) and attendance ----
if (is_post()) {
    $newStatus = post_string('attendance');
    $action    = post_string('action');
    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
    } elseif ($action === 'add_booking') {
        $code = post_string('member');
        $stmt = db()->prepare('SELECT id, full_name, status, membership_end FROM members WHERE member_code = ? OR username = ?');
        $stmt->execute([$code, $code]);
        $m = $stmt->fetch();
        if (!$m || $m['status'] !== 'active') {
            set_flash('danger', $m ? "{$m['full_name']}'s account is deactivated." : 'No member found with that member code or username.');
        } else {
            // Same rules as when members book themselves (full, membership, overlap...).
            $error = book_session((int) $m['id'], $m['membership_end'], $id, $m['full_name']);
            set_flash($error ? 'danger' : 'success', $error ?? "{$m['full_name']} booked into this class.");
        }
    } elseif ($action === 'remove_booking') {
        set_flash(...(cancel_booking((int) ($_POST['member_id'] ?? 0), $id)
            ? ['success', 'Booking removed. The spot is free again.']
            : ['warning', 'That booking can no longer be removed (the class may have started).']));
    } elseif (!$canMark) {
        set_flash('danger', 'Attendance can only be marked once the class has started.');
    } elseif (in_array($newStatus, ['booked', 'attended', 'no_show'], true)) {
        // Only bookings of THIS session that were not cancelled by the member.
        $sql  = "UPDATE bookings SET status = ? WHERE schedule_id = ? AND status <> 'cancelled'";
        $args = [$newStatus, $id];
        if (post_string('booking_id') !== 'all') {
            $sql   .= ' AND id = ?';
            $args[] = (int) $_POST['booking_id'];
        } elseif ($newStatus === 'attended') {
            $sql .= " AND status = 'booked'";       // "mark the rest attended" leaves no-shows alone
        }
        db()->prepare($sql)->execute($args);
    }
    redirect('class_roster.php?id=' . $id);
}

$stmt = db()->prepare(
    "SELECT b.id, b.member_id, b.status, b.booked_at, m.member_code, m.full_name, m.username
       FROM bookings b
       JOIN members m ON m.id = b.member_id
      WHERE b.schedule_id = ?
      ORDER BY b.status = 'cancelled', m.full_name"
);
$stmt->execute([$id]);
$bookings = $stmt->fetchAll();

$active   = array_filter($bookings, fn ($b) => $b['status'] !== 'cancelled');
$counts   = array_count_values(array_column($active, 'status'));
$capacity = (int) $session['capacity'];

$statusBadges = [
    'booked'    => ['Booked', 'primary'],
    'attended'  => ['Attended', 'success'],
    'no_show'   => ['No-show', 'danger'],
    'cancelled' => ['Cancelled', 'secondary'],
];

$pageTitle = 'Roster - ' . $session['class_name'];
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('bookings.php')) ?>">Session Rosters</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= e($session['class_name']) ?></li>
    </ol>
</nav>

<div class="d-flex flex-wrap justify-content-between align-items-start mb-3 gap-2">
    <div>
        <h1 class="h3 mb-1"><?= e($session['class_name']) ?>
            <?php if ($cancelled): ?><span class="badge text-bg-secondary fs-6 align-middle">Class cancelled</span><?php endif; ?>
        </h1>
        <div class="text-muted">
            <i class="bi bi-calendar-event me-1"></i><?= e(date('l, j M Y', strtotime($session['schedule_date']))) ?>
            · <?= e(substr($session['start_time'], 0, 5)) ?>–<?= e(substr($session['end_time'], 0, 5)) ?>
            · <i class="bi bi-person-badge me-1"></i><?= e($session['trainer_name'] ?? 'No trainer') ?>
            <?php if ($session['room']): ?>· <i class="bi bi-geo-alt me-1"></i><?= e($session['room']) ?><?php endif; ?>
        </div>
    </div>
    <div class="text-end">
        <div class="fs-4 fw-semibold"><?= count($active) ?> / <?= $capacity ?></div>
        <div class="small text-muted">
            <?= count($active) >= $capacity ? '<span class="badge text-bg-danger">Full</span>' : ($capacity - count($active)) . ' spots left' ?>
        </div>
    </div>
</div>

<?php if ($canMark && $active): ?>
    <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
        <span class="small">
            <span class="badge text-bg-success"><?= $counts['attended'] ?? 0 ?> attended</span>
            <span class="badge text-bg-danger"><?= $counts['no_show'] ?? 0 ?> no-show</span>
            <span class="badge text-bg-primary"><?= $counts['booked'] ?? 0 ?> not marked</span>
        </span>
        <?php if (($counts['booked'] ?? 0) > 0): ?>
            <form method="post" class="ms-auto">
                <?= csrf_field() ?>
                <input type="hidden" name="booking_id" value="all">
                <input type="hidden" name="attendance" value="attended">
                <button class="btn btn-sm btn-success"><i class="bi bi-check2-all me-1"></i>Mark the rest attended</button>
            </form>
        <?php endif; ?>
    </div>
<?php elseif ($canEdit): ?>
    <?php
    // Autocomplete list of active members for the "Add a member" box.
    // ponytail: whole list in a <datalist>; switch to a search endpoint if the gym passes ~2000 members.
    $memberOptions = db()->query("SELECT member_code, full_name, username FROM members WHERE status = 'active' ORDER BY full_name")->fetchAll();
    ?>
    <form method="post" class="card border-0 shadow-sm mb-3">
        <div class="card-body d-flex flex-wrap align-items-end gap-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="add_booking">
            <div class="flex-grow-1" style="max-width: 420px">
                <label for="member" class="form-label small mb-1">Book a member in (walk-in or phone booking)</label>
                <input type="text" class="form-control" id="member" name="member" list="member_options"
                       placeholder="Member code or username, e.g. MBR-0001" autocomplete="off" required>
                <datalist id="member_options">
                    <?php foreach ($memberOptions as $o): ?>
                        <option value="<?= e($o['member_code']) ?>"><?= e($o['full_name']) ?> (@<?= e($o['username']) ?>)</option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <button class="btn btn-primary" <?= count($active) >= $capacity ? 'disabled title="Class is full"' : '' ?>>
                <i class="bi bi-person-plus me-1"></i>Add to class
            </button>
        </div>
        <div class="card-footer bg-white small text-muted">Same rules as member booking: free spot, membership valid on the class date, no overlapping class. Attendance can be marked once the class starts.</div>
    </form>
<?php endif; ?>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead class="table-light">
                <tr><th>#</th><th>Member</th><th>Code</th><th>Booked on</th><th>Status</th><?php if ($canMark): ?><th class="text-end">Attendance</th><?php elseif ($canEdit): ?><th></th><?php endif; ?></tr>
            </thead>
            <tbody>
            <?php if (!$bookings): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No one has booked this class yet.</td></tr>
            <?php endif; ?>
            <?php $n = 0; foreach ($bookings as $b): [$label, $color] = $statusBadges[$b['status']]; $isCancelled = $b['status'] === 'cancelled'; ?>
                <tr class="<?= $isCancelled ? 'text-muted' : '' ?>">
                    <td><?= $isCancelled ? '' : ++$n ?></td>
                    <td><?= e($b['full_name']) ?> <span class="text-muted small">@<?= e($b['username']) ?></span></td>
                    <td class="text-nowrap"><?= e($b['member_code']) ?></td>
                    <td class="small text-nowrap"><?= e(date('j M Y, H:i', strtotime($b['booked_at']))) ?></td>
                    <td><span class="badge text-bg-<?= e($color) ?>"><?= e($label) ?></span></td>
                    <?php if ($canMark): ?>
                        <td class="text-end text-nowrap">
                            <?php if (!$isCancelled): ?>
                                <form method="post" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="booking_id" value="<?= (int) $b['id'] ?>">
                                    <div class="btn-group btn-group-sm" role="group" aria-label="Attendance for <?= e($b['full_name']) ?>">
                                        <button name="attendance" value="attended"
                                                class="btn <?= $b['status'] === 'attended' ? 'btn-success' : 'btn-outline-success' ?>">Attended</button>
                                        <button name="attendance" value="no_show"
                                                class="btn <?= $b['status'] === 'no_show' ? 'btn-danger' : 'btn-outline-danger' ?>">No-show</button>
                                        <?php if ($b['status'] !== 'booked'): ?>
                                            <button name="attendance" value="booked" class="btn btn-outline-secondary" title="Undo">
                                                <i class="bi bi-arrow-counterclockwise"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </td>
                    <?php elseif ($canEdit): ?>
                        <td class="text-end">
                            <?php if ($b['status'] === 'booked'): ?>
                                <form method="post" class="d-inline"
                                      onsubmit="return confirm(<?= e(json_encode("Remove {$b['full_name']} from this class?")) ?>)">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="remove_booking">
                                    <input type="hidden" name="member_id" value="<?= (int) $b['member_id'] ?>">
                                    <button class="btn btn-sm btn-outline-danger"><i class="bi bi-person-dash me-1"></i>Remove</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
