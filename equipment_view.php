<?php
/**
 * Staff page: one piece of equipment - details, log maintenance, maintenance history, retire.
 *   equipment_view.php?id=3
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id   = (int) ($_GET['id'] ?? 0);
$stmt = db()->prepare('SELECT * FROM equipment WHERE id = ?');
$stmt->execute([$id]);
$item = $stmt->fetch();
if (!$item) {
    set_flash('danger', 'Equipment not found.');
    redirect('equipment.php');
}

$today  = date('Y-m-d');
$errors = [];
$log    = [
    'maintenance_date' => $today, 'issue' => '', 'action_taken' => '', 'cost' => '0.00', 'status_after' => 'operational',
    // Keep the current schedule unless staff change it.
    'next_due_date'    => ($item['next_maintenance_date'] ?? '') > $today ? $item['next_maintenance_date'] : '',
];

if (is_post()) {
    $action = post_string('action');

    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    } elseif ($action === 'retire' || $action === 'restore') {
        $retire = $action === 'retire';
        db()->prepare("UPDATE equipment SET status = ? WHERE id = ? AND (status = 'retired') = ?")
            ->execute([$retire ? 'retired' : 'operational', $id, $retire ? 0 : 1]);
        set_flash('success', $retire
            ? 'Equipment retired. Its history is kept.'
            : 'Equipment restored as Operational. Log maintenance if it needs work first.');
        redirect('equipment_view.php?id=' . $id);
    } elseif ($action === 'log') {
        foreach (array_keys($log) as $field) {
            $log[$field] = post_string($field);
        }
        if (!is_valid_date($log['maintenance_date']) || $log['maintenance_date'] > $today) {
            $errors[] = 'Maintenance date must be a valid date, not in the future.';
        }
        if (mb_strlen($log['issue']) < 2 || mb_strlen($log['issue']) > 1000) {
            $errors[] = 'Please describe the issue (2 to 1000 characters).';
        }
        if (mb_strlen($log['action_taken']) < 2 || mb_strlen($log['action_taken']) > 1000) {
            $errors[] = 'Please describe the action taken (2 to 1000 characters).';
        }
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $log['cost'])) {
            $errors[] = 'Cost must be an amount in RM with up to 2 decimals, e.g. 0, 85 or 85.50.';
        }
        if (!isset(EQUIPMENT_STATUSES[$log['status_after']]) || $log['status_after'] === 'retired') {
            $errors[] = 'Please choose the status after this maintenance.';
        }
        if ($log['next_due_date'] !== ''
            && (!is_valid_date($log['next_due_date']) || $log['next_due_date'] <= $log['maintenance_date'])) {
            $errors[] = 'Next service date must be a valid date after the maintenance date.';
        }

        if (!$errors) {
            $pdo  = db();
            $next = $log['next_due_date'] === '' ? null : $log['next_due_date'];
            $pdo->beginTransaction();
            // Lock the row so a "retire" at the same moment can't slip in between.
            $lock = $pdo->prepare('SELECT status FROM equipment WHERE id = ? FOR UPDATE');
            $lock->execute([$id]);
            if ($lock->fetchColumn() === 'retired') {
                $pdo->rollBack();
                $errors[] = 'This equipment is retired. Restore it before logging maintenance.';
            } else {
                // The entry and the status change are saved together, or not at all.
                $pdo->prepare('INSERT INTO maintenance_logs
                                  (equipment_id, maintenance_date, issue, action_taken, status_after, cost, next_due_date, recorded_by)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$id, $log['maintenance_date'], $log['issue'], $log['action_taken'],
                               $log['status_after'], $log['cost'], $next, $admin['id']]);
                $pdo->prepare('UPDATE equipment
                                  SET status = ?, next_maintenance_date = ?,
                                      last_maintenance_date = GREATEST(COALESCE(last_maintenance_date, ?), ?)
                                WHERE id = ?')
                    ->execute([$log['status_after'], $next, $log['maintenance_date'], $log['maintenance_date'], $id]);
                $pdo->commit();
                set_flash('success', 'Maintenance logged. Status is now ' . EQUIPMENT_STATUSES[$log['status_after']][0] . '.');
                redirect('equipment_view.php?id=' . $id);
            }
        }
    }
}

$history = db()->prepare(
    'SELECT l.*, a.full_name AS recorded_by_name
       FROM maintenance_logs l
       LEFT JOIN admins a ON a.id = l.recorded_by
      WHERE l.equipment_id = ?
      ORDER BY l.maintenance_date DESC, l.id DESC'
);
$history->execute([$id]);
$history   = $history->fetchAll();
$totalCost = array_sum(array_column($history, 'cost'));
$retired   = $item['status'] === 'retired';
$alert     = service_alert($item['next_maintenance_date'], $item['status']);

$pageTitle = $item['equipment_name'];
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('equipment.php')) ?>">Equipment</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= e($item['equipment_code']) ?></li>
    </ol>
</nav>

<div class="d-flex flex-wrap justify-content-between align-items-start mb-3 gap-2">
    <div>
        <h1 class="h3 mb-1"><?= e($item['equipment_name']) ?></h1>
        <span class="text-muted me-2"><?= e($item['equipment_code']) ?></span>
        <?= equipment_status_badge($item['status']) ?>
        <?php if ($alert): ?><span class="badge text-bg-<?= e($alert[2]) ?>">Service: <?= e($alert[1]) ?></span><?php endif; ?>
    </div>
    <div class="d-flex gap-2">
        <a href="<?= e(url('equipment_form.php?id=' . $id)) ?>" class="btn btn-outline-primary"><i class="bi bi-pencil me-1"></i>Edit</a>
        <form method="post"
              <?= $retired ? '' : 'onsubmit="return confirm(' . e(json_encode("Retire {$item['equipment_name']}? It will be hidden from the main list. Its history is kept.")) . ')"' ?>>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="<?= $retired ? 'restore' : 'retire' ?>">
            <?php if ($retired): ?>
                <button class="btn btn-outline-success"><i class="bi bi-arrow-counterclockwise me-1"></i>Restore</button>
            <?php else: ?>
                <button class="btn btn-outline-danger"><i class="bi bi-archive me-1"></i>Retire</button>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php if ($errors): ?>
    <div class="alert alert-danger">
        <ul class="mb-0 ps-3"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<div class="row g-4 mb-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h6 text-muted mb-3">Details</h2>
                <dl class="row mb-0">
                    <?php foreach ([
                        'Category'         => $item['category'],
                        'Location'         => $item['location'],
                        'Purchase date'    => $item['purchase_date'],
                        'Last maintained'  => $item['last_maintenance_date'],
                        'Next service due' => $item['next_maintenance_date'],
                        'Total cost'       => format_rm($totalCost),
                    ] as $label => $value): ?>
                        <dt class="col-6 fw-normal text-muted"><?= e($label) ?></dt>
                        <dd class="col-6"><?= e($value ?: '—') ?></dd>
                    <?php endforeach; ?>
                </dl>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5 mb-3"><i class="bi bi-wrench-adjustable me-1"></i>Log maintenance</h2>
                <?php if ($retired): ?>
                    <p class="text-muted mb-0">This equipment is retired. Restore it to log new maintenance.</p>
                <?php else: ?>
                    <form method="post" class="needs-validation" novalidate>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="log">
                        <div class="row g-3">
                            <div class="col-sm-4">
                                <label for="maintenance_date" class="form-label">Date</label>
                                <input type="date" class="form-control" id="maintenance_date" name="maintenance_date"
                                       value="<?= e($log['maintenance_date']) ?>" max="<?= e($today) ?>" required>
                            </div>
                            <div class="col-sm-4">
                                <label for="cost" class="form-label">Cost</label>
                                <div class="input-group">
                                    <span class="input-group-text">RM</span>
                                    <input type="number" class="form-control" id="cost" name="cost" value="<?= e($log['cost']) ?>"
                                           min="0" step="0.01" required>
                                </div>
                            </div>
                            <div class="col-sm-4">
                                <label for="status_after" class="form-label">Status after this</label>
                                <select class="form-select" id="status_after" name="status_after">
                                    <?php foreach (EQUIPMENT_STATUSES as $key => [$label]): if ($key === 'retired') continue; ?>
                                        <option value="<?= e($key) ?>" <?= $log['status_after'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <label for="issue" class="form-label">Issue</label>
                                <textarea class="form-control" id="issue" name="issue" rows="2" minlength="2" maxlength="1000"
                                          placeholder="e.g. Belt slipping at high speed" required><?= e($log['issue']) ?></textarea>
                                <div class="invalid-feedback">Please describe the issue.</div>
                            </div>
                            <div class="col-12">
                                <label for="action_taken" class="form-label">Action taken</label>
                                <textarea class="form-control" id="action_taken" name="action_taken" rows="2" minlength="2" maxlength="1000"
                                          placeholder="e.g. Belt replaced and tightened" required><?= e($log['action_taken']) ?></textarea>
                                <div class="invalid-feedback">Please describe what was done.</div>
                            </div>
                            <div class="col-sm-6">
                                <label for="next_due_date" class="form-label">Next service due <span class="text-muted small">(optional)</span></label>
                                <input type="date" class="form-control" id="next_due_date" name="next_due_date" value="<?= e($log['next_due_date']) ?>">
                                <div class="form-text">Blank = no service scheduled.</div>
                            </div>
                        </div>
                        <button class="btn btn-primary mt-3"><i class="bi bi-save me-1"></i>Save Entry</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body pb-0 d-flex justify-content-between align-items-center">
        <h2 class="h5 mb-3"><i class="bi bi-clock-history me-1"></i>Maintenance history</h2>
        <span class="text-muted small mb-3"><?= count($history) ?> entries · Total <?= e(format_rm($totalCost)) ?></span>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead class="table-light">
                <tr><th>Date</th><th>Issue</th><th>Action taken</th><th>Status after</th><th class="text-end">Cost</th><th>Next due</th><th>Logged by</th></tr>
            </thead>
            <tbody>
            <?php if (!$history): ?>
                <tr><td colspan="7" class="text-center text-muted py-4">No maintenance recorded yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($history as $entry): ?>
                <tr>
                    <td class="text-nowrap"><?= e(date('j M Y', strtotime($entry['maintenance_date']))) ?></td>
                    <td><?= nl2br(e($entry['issue'])) ?></td>
                    <td><?= nl2br(e($entry['action_taken'])) ?></td>
                    <td><?= equipment_status_badge($entry['status_after']) ?></td>
                    <td class="text-end text-nowrap"><?= e(format_rm($entry['cost'])) ?></td>
                    <td class="text-nowrap"><?= e($entry['next_due_date'] ?? '—') ?></td>
                    <td class="small"><?= e($entry['recorded_by_name'] ?? '—') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
