<?php
/**
 * Staff page: assign a plan to a member, or renew their current plan.
 *   membership.php?id=5
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id = (int) ($_GET['id'] ?? 0);

function load_member_membership(int $id): ?array
{
    $stmt = db()->prepare(
        'SELECT m.id, m.member_code, m.full_name, m.username, m.status,
                m.plan_id, m.membership_start, m.membership_end,
                p.plan_name, p.duration_days, p.price, p.status AS plan_status
           FROM members m
           LEFT JOIN membership_plans p ON p.id = m.plan_id
          WHERE m.id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

$member = load_member_membership($id);
if (!$member) {
    set_flash('danger', 'Member not found.');
    redirect('members.php');
}

$plans  = db()->query("SELECT id, plan_name, duration_days, price FROM membership_plans
                        WHERE status = 'active' ORDER BY duration_days, plan_name")->fetchAll();
$plansById = array_column($plans, null, 'id');

/** [new start, new end] if the member's current plan can be renewed, otherwise null. */
function renewal_for(array $m): ?array
{
    if ($m['plan_id'] === null || $m['membership_end'] === null || $m['plan_status'] !== 'active') {
        return null;
    }
    return renewal_dates($m['membership_start'], $m['membership_end'], (int) $m['duration_days']);
}

$renewal = renewal_for($member);

/** FR_2.6: record what was assigned / renewed, with the plan name and price at that moment. */
function record_membership_history(int $memberId, array $plan, string $action, string $start, string $end, int $adminId): void
{
    db()->prepare('INSERT INTO membership_history (member_id, plan_id, plan_name, action, start_date, end_date, price, recorded_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$memberId, $plan['id'], $plan['plan_name'], $action, $start, $end, $plan['price'], $adminId]);
}

/** FR_2.7: the member's pending plan request (at most one), or null. */
function load_pending_request(int $memberId): ?array
{
    $stmt = db()->prepare(
        "SELECT r.id, r.plan_id, r.created_at, p.plan_name, p.price, p.duration_days, p.status AS plan_status
           FROM membership_requests r JOIN membership_plans p ON p.id = r.plan_id
          WHERE r.member_id = ? AND r.status = 'pending'"
    );
    $stmt->execute([$memberId]);
    return $stmt->fetch() ?: null;
}

/** Approve / reject a pending request. False if it was already handled (or cancelled by the member). */
function close_request(int $requestId, int $memberId, string $status, int $adminId): bool
{
    $stmt = db()->prepare("UPDATE membership_requests SET status = ?, decided_by = ?, decided_at = NOW()
                            WHERE id = ? AND member_id = ? AND status = 'pending'");
    $stmt->execute([$status, $adminId, $requestId, $memberId]);
    return $stmt->rowCount() > 0;
}

$request   = load_pending_request($id);
$requestId = (int) ($_POST['request_id'] ?? 0);           // set when staff approve from the request card
$errors    = [];
$startDate = date('Y-m-d');
$earliestStart = date('Y-m-d', strtotime('-30 days'));   // allows late paperwork, blocks typos like 2016
$planId    = (int) ($member['plan_id'] ?? 0);

if (is_post()) {
    $action = post_string('action');

    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    } elseif ($action === 'reject_request') {              // allowed even for deactivated accounts
        set_flash(...(close_request($requestId, $id, 'rejected', (int) $admin['id'])
            ? ['success', 'Plan request rejected.']
            : ['warning', 'That request was already handled or cancelled by the member.']));
        redirect('membership.php?id=' . $id);
    } elseif ($member['status'] !== 'active') {
        $errors[] = 'This member account is deactivated. Re-activate it before changing the membership.';
    } elseif ($action === 'assign') {
        $planId    = (int) ($_POST['plan_id'] ?? 0);
        $startDate = post_string('start_date');
        $date      = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);

        if (!isset($plansById[$planId])) {
            $errors[] = 'Please choose an active plan.';
        }
        if (!$date || $date->format('Y-m-d') !== $startDate) {
            $errors[] = 'Please enter a valid start date.';
        } elseif ($startDate < $earliestStart) {
            $errors[] = 'Start date can be at most 30 days in the past.';
        }
        if (!$errors) {
            $plan = $plansById[$planId];
            $end  = membership_end_date($startDate, (int) $plan['duration_days']);
            $pdo  = db();
            $pdo->beginTransaction();             // dates, history row and request approval are saved together
            $pdo->prepare('UPDATE members SET plan_id = ?, membership_start = ?, membership_end = ? WHERE id = ?')
                ->execute([$planId, $startDate, $end, $id]);
            record_membership_history($id, $plan, 'assign', $startDate, $end, (int) $admin['id']);
            if ($requestId && !close_request($requestId, $id, 'approved', (int) $admin['id'])) {
                $pdo->rollBack();
                set_flash('warning', 'That request was already handled or cancelled by the member. Nothing was changed.');
                redirect('membership.php?id=' . $id);
            }
            $pdo->commit();
            set_flash('success', "{$plan['plan_name']} assigned to {$member['full_name']}" . ($requestId ? ' and the request approved.' : '.'));
            redirect('membership.php?id=' . $id);
        }
    } elseif ($action === 'renew') {
        if ($renewal === null) {
            $errors[] = 'This membership cannot be renewed. Please assign an active plan instead.';
        } elseif (post_string('expected_end') !== $member['membership_end']) {
            // The page was out of date (e.g. Renew clicked twice) - don't extend twice.
            $errors[] = 'This membership was changed a moment ago. Please check the dates below and try again.';
        } else {
            // WHERE membership_end = ? makes a double submit a no-op instead of a double extension.
            $pdo  = db();
            $pdo->beginTransaction();
            $stmt = $pdo->prepare('UPDATE members SET membership_start = ?, membership_end = ?
                                    WHERE id = ? AND membership_end = ?');
            $stmt->execute([$renewal[0], $renewal[1], $id, $member['membership_end']]);
            if ($stmt->rowCount()) {
                // History records only the period this renewal added: the last duration_days days up to the new end.
                $days   = (int) $member['duration_days'];
                $period = (new DateTimeImmutable($renewal[1]))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
                record_membership_history($id, ['id' => $member['plan_id'], 'plan_name' => $member['plan_name'], 'price' => $member['price']],
                                          'renew', $period, $renewal[1], (int) $admin['id']);
                if ($requestId && !close_request($requestId, $id, 'approved', (int) $admin['id'])) {
                    $pdo->rollBack();
                    set_flash('warning', 'That request was already handled or cancelled by the member. Nothing was changed.');
                    redirect('membership.php?id=' . $id);
                }
                $pdo->commit();
                set_flash('success', 'Membership renewed until ' . date('j M Y', strtotime($renewal[1])) . ($requestId ? ' and the request approved.' : '.'));
                redirect('membership.php?id=' . $id);
            }
            $pdo->rollBack();
            $errors[] = 'This membership was changed a moment ago. Please check the dates below and try again.';
        }
    }
    if ($errors) {                       // show fresh data next to the error
        $member  = load_member_membership($id);
        $renewal = renewal_for($member);
        $request = load_pending_request($id);
    }
}

// Approving a request: renew if it's the member's current plan and renewable, otherwise assign.
// An active member switching plans starts the day after the current one ends, so no paid days are lost.
$requestRenews = $request && $renewal && (int) $request['plan_id'] === (int) $member['plan_id'];
$requestStart  = is_post() && $requestId ? $startDate
    : ($member['membership_end'] && $member['membership_end'] >= date('Y-m-d')
        ? date('Y-m-d', strtotime($member['membership_end'] . ' +1 day')) : date('Y-m-d'));

[$badgeText, $badgeColor] = membership_badge($member['membership_end']);

$history = db()->prepare(
    'SELECT h.*, a.full_name AS recorded_by_name
       FROM membership_history h
       LEFT JOIN admins a ON a.id = h.recorded_by
      WHERE h.member_id = ?
      ORDER BY h.created_at DESC, h.id DESC'
);
$history->execute([$id]);
$history = $history->fetchAll();

$pageTitle = 'Membership - ' . $member['full_name'];
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('members.php')) ?>">Members</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= e($member['member_code']) ?></li>
    </ol>
</nav>

<h1 class="h3 mb-1"><?= e($member['full_name']) ?></h1>
<p class="text-muted mb-3"><?= e($member['member_code']) ?> · @<?= e($member['username']) ?>
    <?php if ($member['status'] !== 'active'): ?><span class="badge text-bg-secondary ms-1">Account deactivated</span><?php endif; ?>
</p>

<?php if ($errors): ?>
    <div class="alert alert-danger">
        <ul class="mb-0 ps-3"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<?php if ($request): ?>
    <div class="card border-0 shadow-sm border-start border-4 border-info mb-4">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                <h2 class="h5 mb-0"><i class="bi bi-hourglass-split me-1 text-info"></i>Plan request from member</h2>
                <span class="small text-muted">Sent <?= e(date('j M Y, H:i', strtotime($request['created_at']))) ?></span>
            </div>
            <p class="mb-3">
                <strong><?= e($request['plan_name']) ?></strong> · <?= e(plan_duration_text((int) $request['duration_days'])) ?>
                · <strong><?= e(format_rm($request['price'])) ?></strong>
                <span class="text-muted">— <?= $requestRenews ? 'renewal of the current plan' : ($member['plan_id'] ? 'change of plan' : 'new membership') ?></span>
            </p>

            <?php if ($member['status'] !== 'active'): ?>
                <p class="text-muted small">The account is deactivated. Re-activate it to approve, or reject the request.</p>
            <?php elseif ($request['plan_status'] !== 'active'): ?>
                <div class="alert alert-warning small py-2">This plan has been deactivated since the request was made. Reject it and ask the member to choose another plan.</div>
            <?php elseif ($requestRenews): ?>
                <form method="post" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="renew">
                    <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                    <input type="hidden" name="expected_end" value="<?= e($member['membership_end']) ?>">
                    <p class="small text-muted mb-2">New expiry after approval: <strong><?= e($renewal[1]) ?></strong></p>
                    <button class="btn btn-success"><i class="bi bi-check2-circle me-1"></i>Payment received — Approve &amp; Renew</button>
                </form>
            <?php else: ?>
                <form method="post" class="d-flex flex-wrap align-items-end gap-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="assign">
                    <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                    <input type="hidden" name="plan_id" value="<?= (int) $request['plan_id'] ?>">
                    <div>
                        <label for="request_start" class="form-label small mb-1">Start date</label>
                        <input type="date" class="form-control" id="request_start" name="start_date"
                               value="<?= e($requestStart) ?>" min="<?= e($earliestStart) ?>" required>
                    </div>
                    <button class="btn btn-success"><i class="bi bi-check2-circle me-1"></i>Payment received — Approve</button>
                </form>
                <?php if ($member['membership_end'] && $member['membership_end'] >= date('Y-m-d')): ?>
                    <p class="small text-muted mt-2 mb-0">Starts the day after the current plan ends by default, so no paid days are lost.</p>
                <?php endif; ?>
            <?php endif; ?>

            <form method="post" class="mt-3" onsubmit="return confirm('Reject this plan request?')">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reject_request">
                <input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>">
                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-x-circle me-1"></i>Reject request</button>
            </form>
        </div>
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h6 text-muted mb-3">Current membership</h2>
                <dl class="row mb-0">
                    <dt class="col-5 fw-normal text-muted">Status</dt>
                    <dd class="col-7"><span class="badge text-bg-<?= e($badgeColor) ?>"><?= e($badgeText) ?></span></dd>
                    <dt class="col-5 fw-normal text-muted">Plan</dt>
                    <dd class="col-7">
                        <?= e($member['plan_name'] ?? '—') ?>
                        <?php if ($member['plan_status'] === 'inactive'): ?><div class="small text-muted">(plan deactivated)</div><?php endif; ?>
                    </dd>
                    <dt class="col-5 fw-normal text-muted">Start date</dt>
                    <dd class="col-7"><?= $member['membership_start'] ? e(date('j M Y', strtotime($member['membership_start']))) : '—' ?></dd>
                    <dt class="col-5 fw-normal text-muted">Expiry date</dt>
                    <dd class="col-7 mb-0"><?= $member['membership_end'] ? e(date('j M Y', strtotime($member['membership_end']))) : '—' ?></dd>
                </dl>
            </div>
        </div>
    </div>

    <?php if ($member['status'] === 'active'): ?>
    <div class="col-lg-8">
        <?php if ($renewal): ?>
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <h2 class="h5 mb-2"><i class="bi bi-arrow-repeat me-1"></i>Renew <?= e($member['plan_name']) ?></h2>
                    <p class="text-muted small mb-3">
                        <?= $member['membership_end'] >= date('Y-m-d')
                            ? 'Still active, so the new period is added on after the current expiry date. No days are lost.'
                            : 'Expired, so the new period starts today.' ?>
                    </p>
                    <p class="mb-3">
                        New expiry: <strong><?= e($renewal[1]) ?></strong>
                        <span class="text-muted">· <?= e(plan_duration_text((int) $member['duration_days'])) ?> · <?= e(format_rm($member['price'])) ?></span>
                    </p>
                    <form method="post" class="d-inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="renew">
                        <input type="hidden" name="expected_end" value="<?= e($member['membership_end']) ?>">
                        <button class="btn btn-success"><i class="bi bi-arrow-repeat me-1"></i>Renew Membership</button>
                    </form>
                </div>
            </div>
        <?php endif; ?>

        <div class="card border-0 shadow-sm">
            <div class="card-body">
                <h2 class="h5 mb-2"><i class="bi bi-card-checklist me-1"></i><?= $member['plan_id'] ? 'Change plan' : 'Assign a plan' ?></h2>
                <?php if ($member['plan_id']): ?>
                    <p class="text-muted small mb-3">This replaces the current plan and dates with a new period.</p>
                <?php endif; ?>

                <?php if (!$plans): ?>
                    <div class="alert alert-info mb-0">
                        There are no active plans yet. <a href="<?= e(url('plan_form.php')) ?>">Create a plan</a> first.
                    </div>
                <?php else: ?>
                    <form method="post" class="needs-validation" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="assign">
                        <div class="row g-3 mb-3">
                            <div class="col-md-7">
                                <label for="plan_id" class="form-label">Plan</label>
                                <select class="form-select" id="plan_id" name="plan_id" required>
                                    <option value="">— Choose a plan —</option>
                                    <?php foreach ($plans as $plan): ?>
                                        <option value="<?= (int) $plan['id'] ?>" data-days="<?= (int) $plan['duration_days'] ?>"
                                            <?= $planId === (int) $plan['id'] ? 'selected' : '' ?>>
                                            <?= e($plan['plan_name']) ?> — <?= e(plan_duration_text((int) $plan['duration_days'])) ?> — <?= e(format_rm($plan['price'])) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="invalid-feedback">Please choose a plan.</div>
                            </div>
                            <div class="col-md-5">
                                <label for="start_date" class="form-label">Start date</label>
                                <input type="date" class="form-control" id="start_date" name="start_date"
                                       value="<?= e($startDate) ?>" min="<?= e($earliestStart) ?>" required>
                                <div class="form-text">Up to 30 days in the past, or any future date.</div>
                                <div class="invalid-feedback">Please choose a start date (at most 30 days ago).</div>
                            </div>
                        </div>
                        <p class="mb-3">Expiry date: <strong id="expiry_preview">—</strong></p>
                        <button class="btn btn-primary"><i class="bi bi-check2-circle me-1"></i>Assign Plan</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<div class="card border-0 shadow-sm mt-4">
    <div class="card-body pb-0 d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-3"><i class="bi bi-clock-history me-1"></i>Membership history</h2>
        <span class="text-muted small mb-3"><?= count($history) ?> entries · Total <?= e(format_rm(array_sum(array_column($history, 'price')))) ?></span>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead class="table-light">
                <tr><th>Recorded</th><th>Action</th><th>Plan</th><th>Period</th><th class="text-end">Price</th><th>By</th></tr>
            </thead>
            <tbody>
            <?php if (!$history): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">No plan has been assigned or renewed yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($history as $h): ?>
                <tr>
                    <td class="small text-nowrap"><?= e(date('j M Y, H:i', strtotime($h['created_at']))) ?></td>
                    <td><span class="badge text-bg-<?= $h['action'] === 'renew' ? 'success' : 'primary' ?>"><?= $h['action'] === 'renew' ? 'Renewed' : 'Assigned' ?></span></td>
                    <td><?= e($h['plan_name']) ?></td>
                    <td class="small text-nowrap"><?= e(date('j M Y', strtotime($h['start_date']))) ?> → <?= e(date('j M Y', strtotime($h['end_date']))) ?></td>
                    <td class="text-end text-nowrap"><?= e(format_rm($h['price'])) ?></td>
                    <td class="small"><?= e($h['recorded_by_name'] ?? '—') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
// Live preview of the expiry date (the server calculates the real value the same way).
(function () {
    const plan = document.getElementById('plan_id'), start = document.getElementById('start_date'),
          out = document.getElementById('expiry_preview');
    if (!plan) return;
    function update() {
        const days = parseInt(plan.selectedOptions[0]?.dataset.days || '0', 10);
        if (!days || !start.value) { out.textContent = '—'; return; }
        const d = new Date(start.value + 'T00:00:00Z');
        d.setUTCDate(d.getUTCDate() + days - 1);
        out.textContent = d.toISOString().slice(0, 10);
    }
    plan.addEventListener('change', update);
    start.addEventListener('input', update);
    update();
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
