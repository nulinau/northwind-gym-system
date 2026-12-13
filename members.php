<?php
/**
 * Staff page (FR_1.4): search members, see account + membership status, deactivate / re-activate.
 * Add / edit: member_form.php · details: member_view.php · plan: membership.php.
 * Staff never see or change passwords.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$q      = trim((string) ($_GET['q'] ?? ''));
$status = in_array($_GET['status'] ?? '', ['active', 'inactive'], true) ? $_GET['status'] : '';
// valid = can use the gym today; renew = expiring within 7 days or already expired
$membership = in_array($_GET['membership'] ?? '', ['valid', 'renew'], true) ? $_GET['membership'] : '';
$filtered     = $q !== '' || $status !== '' || $membership !== '';   // the requests box only shows on the plain list
$onlyRequests = ($_GET['view'] ?? '') === 'requests';               // dashboard "Plan requests" card: just the requests

// ---- Deactivate / activate ----
if (is_post()) {
    $newStatus = post_string('new_status') === 'active' ? 'active' : 'inactive';

    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
    } else {
        $memberId = (int) ($_POST['member_id'] ?? 0);
        $pdo      = db();
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('UPDATE members SET status = ? WHERE id = ?');
        $stmt->execute([$newStatus, $memberId]);
        $changed = $stmt->rowCount() > 0;

        // Deactivating frees the member's spots in classes that haven't started yet.
        $freed = 0;
        if ($changed && $newStatus === 'inactive') {
            $cancel = $pdo->prepare(
                "UPDATE bookings b
                   JOIN class_schedules s ON s.id = b.schedule_id
                    SET b.status = 'cancelled'
                  WHERE b.member_id = ? AND b.status = 'booked'
                    AND TIMESTAMP(s.schedule_date, s.start_time) > ?"
            );
            $cancel->execute([$memberId, date('Y-m-d H:i:s')]);
            $freed = $cancel->rowCount();
            // A deactivated member can't be approved, so close any pending plan request too.
            $pdo->prepare("UPDATE membership_requests SET status = 'rejected', decided_by = ?, decided_at = NOW()
                            WHERE member_id = ? AND status = 'pending'")
                ->execute([$admin['id'], $memberId]);
        }
        $pdo->commit();

        if ($changed) {
            set_flash('success', $newStatus === 'active'
                ? 'Member re-activated.'
                : 'Member deactivated. They can no longer log in.'
                  . ($freed ? " $freed upcoming booking(s) were cancelled to free the spots." : ''));
        }
    }
    // Back to the same search results (the form posts to the current URL, so q/status are in $_GET).
    redirect('members.php?' . http_build_query(array_filter(['q' => $q, 'status' => $status, 'membership' => $membership])));
}

// ---- Search & filter ----
$where  = [];
$params = [];
if ($q !== '') {
    $like    = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(m.member_code LIKE ? OR m.full_name LIKE ? OR m.username LIKE ? OR m.email LIKE ? OR m.phone LIKE ?)';
    array_push($params, $like, $like, $like, $like, '%' . addcslashes(normalize_phone($q), '%_\\') . '%');
}
if ($status !== '') {
    $where[]  = 'm.status = ?';
    $params[] = $status;
}
if ($membership === 'valid') {
    $where[]  = "m.status = 'active' AND m.membership_end >= ?";   // same rule as the dashboard's "Active members" card
    $params[] = date('Y-m-d');
} elseif ($membership === 'renew') {
    $where[]  = 'm.membership_end <= ?';
    $params[] = date('Y-m-d', strtotime('+7 days'));
}

// ponytail: first 100 matches only; add pagination when the gym has more members than that.
$stmt = db()->prepare(
    'SELECT m.id, m.member_code, m.full_name, m.username, m.status, m.membership_end, p.plan_name
       FROM members m
       LEFT JOIN membership_plans p ON p.id = m.plan_id
     ' . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . '
      ORDER BY ' . ($membership === 'renew' ? 'm.membership_end DESC' : 'm.id DESC') . '
      LIMIT 100'
);
$stmt->execute($params);
$members = $stmt->fetchAll();

// FR_2.7: plan requests waiting for payment at the front desk, oldest first.
$requests = db()->query(
    "SELECT r.created_at, m.id AS member_id, m.member_code, m.full_name, p.plan_name, p.price
       FROM membership_requests r
       JOIN members m          ON m.id = r.member_id
       JOIN membership_plans p ON p.id = r.plan_id
      WHERE r.status = 'pending'
      ORDER BY r.created_at"
)->fetchAll();

$pageTitle = 'Members';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <h1 class="h3 mb-0">Members</h1>
    <a href="<?= e(url('member_form.php')) ?>" class="btn btn-primary"><i class="bi bi-person-plus me-1"></i>Add Member</a>
</div>

<?php if ($onlyRequests): ?>
    <a href="<?= e(url('members.php')) ?>" class="btn btn-sm btn-outline-secondary mb-3"><i class="bi bi-arrow-left me-1"></i>All members</a>
    <?php if (!$requests): ?>
        <div class="card border-0 shadow-sm"><div class="card-body text-center text-muted py-4">No pending plan requests.</div></div>
    <?php endif; ?>
<?php endif; ?>

<?php if ($requests && ($onlyRequests || !$filtered)): ?>
    <div class="card border-0 shadow-sm border-start border-4 border-info mb-3" id="requests">
        <div class="card-body pb-2">
            <h2 class="h6 mb-2"><i class="bi bi-hourglass-split me-1 text-info"></i>Pending plan requests (<?= count($requests) ?>)</h2>
        </div>
        <ul class="list-group list-group-flush">
            <?php foreach ($requests as $r): ?>
                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <span class="fw-semibold"><?= e($r['full_name']) ?></span>
                        <span class="text-muted small"><?= e($r['member_code']) ?></span>
                        <div class="small"><?= e($r['plan_name']) ?> · <?= e(format_rm($r['price'])) ?>
                            <span class="text-muted">· sent <?= e(date('j M, H:i', strtotime($r['created_at']))) ?></span></div>
                    </div>
                    <a href="<?= e(url('membership.php?id=' . $r['member_id'])) ?>" class="btn btn-sm btn-outline-primary">
                        <i class="bi bi-check2-square me-1"></i>Review
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if (!$onlyRequests): ?>
<form method="get" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-center">
        <div class="col-md-5">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="search" class="form-control" name="q" value="<?= e($q) ?>"
                       placeholder="Search by name, member code, username, email or phone" aria-label="Search members">
            </div>
        </div>
        <div class="col-md-3">
            <select name="membership" class="form-select" aria-label="Membership">
                <option value="">All memberships</option>
                <option value="valid" <?= $membership === 'valid' ? 'selected' : '' ?>>Active (valid membership)</option>
                <option value="renew" <?= $membership === 'renew' ? 'selected' : '' ?>>Needs renewal (expiring or expired)</option>
            </select>
        </div>
        <div class="col-md-2">
            <select name="status" class="form-select" aria-label="Account status">
                <option value="">All accounts</option>
                <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Enabled</option>
                <option value="inactive" <?= $status === 'inactive' ? 'selected' : '' ?>>Deactivated</option>
            </select>
        </div>
        <div class="col-md-2 d-grid"><button class="btn btn-outline-primary">Search</button></div>
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th>Code</th><th>Name</th><th>Username</th><th>Plan</th>
                    <th>Membership</th><th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$members): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">
                    <?= $q !== '' || $status !== '' || $membership !== '' ? 'No members match your search.' : 'No members yet. Members can register themselves, or click "Add Member".' ?>
                </td></tr>
            <?php endif; ?>
            <?php foreach ($members as $row):
                [$badgeText, $badgeColor] = membership_badge($row['membership_end']);
                $active = $row['status'] === 'active'; ?>
                <tr>
                    <td class="text-nowrap"><?= e($row['member_code']) ?></td>
                    <td>
                        <div class="d-flex align-items-center gap-2">
                            <?= trainer_avatar(['full_name' => $row['full_name']], 34) ?>
                            <a href="<?= e(url('member_view.php?id=' . $row['id'])) ?>" class="fw-semibold text-decoration-none"><?= e($row['full_name']) ?></a>
                        </div>
                    </td>
                    <td><?= e($row['username']) ?></td>
                    <td><?= e($row['plan_name'] ?? '—') ?></td>
                    <td>
                        <span class="badge text-bg-<?= e($badgeColor) ?>"><?= e($badgeText) ?></span>
                        <?php if (!$active): ?><span class="badge text-bg-secondary">Deactivated</span><?php endif; ?>
                        <?php if ($row['membership_end']): ?>
                            <div class="small text-muted">until <?= e(date('j M Y', strtotime($row['membership_end']))) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="text-end text-nowrap">
                        <a href="<?= e(url('member_view.php?id=' . $row['id'])) ?>" class="btn btn-sm btn-outline-secondary">
                            <i class="bi bi-eye me-1"></i>View
                        </a>
                        <?php if ($active): ?>
                            <a href="<?= e(url('membership.php?id=' . $row['id'])) ?>" class="btn btn-sm btn-outline-primary">
                                <i class="bi bi-card-checklist me-1"></i><?= $row['plan_name'] ? 'Renew / Change' : 'Assign Plan' ?>
                            </a>
                        <?php endif; ?>
                        <form method="post" class="d-inline"
                              <?= $active ? 'onsubmit="return confirm(' . e(json_encode("Deactivate {$row['full_name']}? They will not be able to log in.")) . ')"' : '' ?>>
                            <?= csrf_field() ?>
                            <input type="hidden" name="member_id" value="<?= (int) $row['id'] ?>">
                            <input type="hidden" name="new_status" value="<?= $active ? 'inactive' : 'active' ?>">
                            <?php if ($active): ?>
                                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-person-x me-1"></i>Deactivate</button>
                            <?php else: ?>
                                <button class="btn btn-sm btn-outline-success"><i class="bi bi-person-check me-1"></i>Activate</button>
                            <?php endif; ?>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php if (count($members) === 100): ?>
    <p class="text-muted small mt-2">Showing the 100 newest matches. Use search to narrow the list.</p>
<?php endif; ?>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
