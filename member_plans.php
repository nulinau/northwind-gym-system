<?php
/**
 * Member page: active membership plans, with the member's own plan highlighted.
 * FR_2.7: a member can request one plan at a time; staff approve it at the front desk after payment.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$member   = require_member();
$memberId = (int) $member['id'];

if (is_post()) {
    $action = post_string('action');
    if (!verify_csrf()) {
        set_flash('danger', 'Your form expired. Please try again.');
    } elseif ($action === 'request') {
        $plan = db()->prepare("SELECT plan_name, price FROM membership_plans WHERE id = ? AND status = 'active'");
        $plan->execute([(int) ($_POST['plan_id'] ?? 0)]);
        $plan = $plan->fetch();
        if (!$plan) {
            set_flash('danger', 'That plan is no longer available.');
        } else {
            try {
                db()->prepare('INSERT INTO membership_requests (member_id, plan_id) VALUES (?, ?)')
                    ->execute([$memberId, (int) $_POST['plan_id']]);
                set_flash('success', "Request sent for {$plan['plan_name']}. Pay " . format_rm($plan['price'])
                    . ' at the front desk and staff will activate it.');
            } catch (PDOException $ex) {
                if ($ex->getCode() !== '23000') {
                    throw $ex;
                }
                set_flash('warning', 'You already have a pending request. Cancel it first to choose a different plan.');
            }
        }
    } elseif ($action === 'cancel_request') {
        db()->prepare("UPDATE membership_requests SET status = 'cancelled' WHERE member_id = ? AND status = 'pending'")
            ->execute([$memberId]);
        set_flash('success', 'Your plan request was cancelled.');
    }
    redirect('member_plans.php');
}

$pending = db()->prepare(
    "SELECT r.plan_id, r.created_at, p.plan_name, p.price FROM membership_requests r
       JOIN membership_plans p ON p.id = r.plan_id
      WHERE r.member_id = ? AND r.status = 'pending'"
);
$pending->execute([$memberId]);
$pending = $pending->fetch() ?: null;

$plans = db()->query(
    "SELECT id, plan_name, duration_days, price, description FROM membership_plans
      WHERE status = 'active' ORDER BY duration_days, price"
)->fetchAll();

[$badgeText, $badgeColor] = membership_badge($member['membership_end']);

$pageTitle = 'Membership Plans';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1">Membership Plans</h1>
        <p class="text-muted mb-0">Request a plan here, then pay at the front desk. Staff will activate it.</p>
    </div>
    <div class="small text-end">
        Your membership: <span class="badge text-bg-<?= e($badgeColor) ?>"><?= e($badgeText) ?></span>
        <?php if ($member['membership_end']): ?><div class="text-muted">until <?= e(date('j M Y', strtotime($member['membership_end']))) ?></div><?php endif; ?>
    </div>
</div>

<?php if ($pending): ?>
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <i class="bi bi-hourglass-split me-1"></i>Your request for <strong><?= e($pending['plan_name']) ?></strong>
            (<?= e(format_rm($pending['price'])) ?>) is waiting for payment at the front desk.
            <span class="small text-muted">Sent <?= e(date('j M Y, H:i', strtotime($pending['created_at']))) ?></span>
        </div>
        <form method="post" class="m-0" onsubmit="return confirm('Cancel your plan request?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="cancel_request">
            <button class="btn btn-sm btn-outline-secondary">Cancel request</button>
        </form>
    </div>
<?php endif; ?>

<div class="row g-4">
    <?php if (!$plans): ?>
        <div class="col-12"><div class="alert alert-info mb-0">No plans are available right now. Please ask at the front desk.</div></div>
    <?php endif; ?>
    <?php foreach ($plans as $plan): $current = (int) $plan['id'] === (int) $member['plan_id']; ?>
        <div class="col-sm-6 col-lg-4">
            <div class="card member-card h-100 shadow-sm <?= $current ? 'border-2 border-success' : 'border-0' ?>">
                <div class="card-body d-flex flex-column">
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <h2 class="h5 mb-0"><?= e($plan['plan_name']) ?></h2>
                        <?php if ($current): ?><span class="badge text-bg-success">Your plan</span><?php endif; ?>
                    </div>
                    <div class="display-6 fw-semibold member-accent mb-1"><?= e(format_rm($plan['price'])) ?></div>
                    <div class="text-muted small mb-3"><?= e(plan_duration_text((int) $plan['duration_days'])) ?></div>
                    <?php if ($plan['description']): ?>
                        <p class="small mb-3"><?= nl2br(e($plan['description'])) ?></p>
                    <?php endif; ?>
                    <div class="mt-auto">
                        <?php if ($pending && (int) $pending['plan_id'] === (int) $plan['id']): ?>
                            <button class="btn btn-secondary w-100" disabled><i class="bi bi-hourglass-split me-1"></i>Requested</button>
                        <?php elseif (!$pending): ?>
                            <form method="post" class="m-0"
                                  onsubmit="return confirm(<?= e(json_encode("Request {$plan['plan_name']} (" . format_rm($plan['price']) . ')? You pay at the front desk.')) ?>)">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="request">
                                <input type="hidden" name="plan_id" value="<?= (int) $plan['id'] ?>">
                                <button class="btn btn-member w-100">
                                    <i class="bi bi-<?= $current ? 'arrow-repeat' : 'hand-index' ?> me-1"></i><?= $current ? 'Request renewal' : 'Request this plan' ?>
                                </button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
