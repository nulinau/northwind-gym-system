<?php
/**
 * Staff page: equipment list with status filter and maintenance alert filter
 * (Overdue / Due soon / OK / Not scheduled). Most urgent items are listed first.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$q       = trim((string) ($_GET['q'] ?? ''));
$status  = array_key_exists($_GET['status'] ?? '', EQUIPMENT_STATUSES) ? $_GET['status'] : '';
$service = in_array($_GET['service'] ?? '', ['overdue', 'due_soon', 'ok', 'not_scheduled'], true) ? $_GET['service'] : '';

$where  = [];
$params = [];
if ($q !== '') {
    $like    = '%' . addcslashes($q, '%_\\') . '%';
    $where[] = '(equipment_code LIKE ? OR equipment_name LIKE ? OR category LIKE ? OR location LIKE ?)';
    array_push($params, $like, $like, $like, $like);
}
if ($status !== '') {
    $where[]  = 'status = ?';
    $params[] = $status;
} else {
    $where[] = "status <> 'retired'";          // retired items only show when asked for
}
// Dates come from PHP so the filter always agrees with the badges.
$today = date('Y-m-d');
$week  = date('Y-m-d', strtotime('+7 days'));
switch ($service) {
    case 'overdue':       $where[] = 'next_maintenance_date < ?';             $params[] = $today; break;
    case 'due_soon':      $where[] = 'next_maintenance_date BETWEEN ? AND ?'; array_push($params, $today, $week); break;
    case 'ok':            $where[] = 'next_maintenance_date > ?';             $params[] = $week; break;
    case 'not_scheduled': $where[] = 'next_maintenance_date IS NULL'; break;
}
if ($service !== '') {
    $where[] = "status <> 'retired'";
}

$stmt = db()->prepare(
    'SELECT * FROM equipment WHERE ' . implode(' AND ', $where) . '
      ORDER BY status = \'retired\', next_maintenance_date IS NULL, next_maintenance_date, equipment_name'
);
$stmt->execute($params);
$items = $stmt->fetchAll();

// Alert counts for the summary buttons (items in use only).
$counts = db()->prepare(
    "SELECT SUM(next_maintenance_date < ?) AS overdue,
            SUM(next_maintenance_date BETWEEN ? AND ?) AS due_soon
       FROM equipment WHERE status <> 'retired'"
);
$counts->execute([$today, $today, $week]);
$counts = $counts->fetch();

$filterUrl = fn (array $change) => url('equipment.php?' . http_build_query(array_filter(
    array_merge(['q' => $q, 'status' => $status, 'service' => $service], $change)
)));

$pageTitle = 'Equipment';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
    <h1 class="h3 mb-0">Equipment</h1>
    <a href="<?= e(url('equipment_form.php')) ?>" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Add Equipment</a>
</div>

<?php if ((int) $counts['overdue'] || (int) $counts['due_soon']): ?>
    <div class="d-flex flex-wrap gap-2 mb-3">
        <?php if ((int) $counts['overdue']): ?>
            <a href="<?= e($filterUrl(['service' => 'overdue', 'status' => ''])) ?>" class="btn btn-sm btn-danger">
                <i class="bi bi-exclamation-octagon me-1"></i><?= (int) $counts['overdue'] ?> overdue for service
            </a>
        <?php endif; ?>
        <?php if ((int) $counts['due_soon']): ?>
            <a href="<?= e($filterUrl(['service' => 'due_soon', 'status' => ''])) ?>" class="btn btn-sm btn-warning">
                <i class="bi bi-clock me-1"></i><?= (int) $counts['due_soon'] ?> due within 7 days
            </a>
        <?php endif; ?>
    </div>
<?php endif; ?>

<form method="get" class="card border-0 shadow-sm mb-3">
    <div class="card-body row g-2 align-items-center">
        <div class="col-md-5">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search"></i></span>
                <input type="search" class="form-control" name="q" value="<?= e($q) ?>"
                       placeholder="Search by name, code, category or location" aria-label="Search equipment">
            </div>
        </div>
        <div class="col-md-3">
            <select name="status" class="form-select" aria-label="Status">
                <option value="">All in use</option>
                <?php foreach (EQUIPMENT_STATUSES as $key => [$label]): ?>
                    <option value="<?= e($key) ?>" <?= $status === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <select name="service" class="form-select" aria-label="Maintenance alert">
                <option value="">Any service date</option>
                <option value="overdue" <?= $service === 'overdue' ? 'selected' : '' ?>>Overdue</option>
                <option value="due_soon" <?= $service === 'due_soon' ? 'selected' : '' ?>>Due soon</option>
                <option value="ok" <?= $service === 'ok' ? 'selected' : '' ?>>OK</option>
                <option value="not_scheduled" <?= $service === 'not_scheduled' ? 'selected' : '' ?>>Not scheduled</option>
            </select>
        </div>
        <div class="col-md-2 d-grid"><button class="btn btn-outline-primary">Filter</button></div>
    </div>
</form>

<div class="card border-0 shadow-sm">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr><th>Code</th><th>Equipment</th><th>Location</th><th>Status</th><th>Next service</th><th class="text-end"></th></tr>
            </thead>
            <tbody>
            <?php if (!$items): ?>
                <tr><td colspan="6" class="text-center text-muted py-4">
                    <?= $q !== '' || $status !== '' || $service !== '' ? 'No equipment matches your filters.' : 'No equipment yet. Click "Add Equipment" to add one.' ?>
                </td></tr>
            <?php endif; ?>
            <?php foreach ($items as $item): $alert = service_alert($item['next_maintenance_date'], $item['status']); ?>
                <tr>
                    <td class="text-nowrap"><?= e($item['equipment_code']) ?></td>
                    <td>
                        <div class="fw-semibold"><?= e($item['equipment_name']) ?></div>
                        <div class="small text-muted"><?= e($item['category'] ?? '') ?></div>
                    </td>
                    <td><?= e($item['location'] ?? '—') ?></td>
                    <td><?= equipment_status_badge($item['status']) ?></td>
                    <td>
                        <?php if ($alert): ?>
                            <span class="badge text-bg-<?= e($alert[2]) ?>"><?= e($alert[1]) ?></span>
                            <?php if ($item['next_maintenance_date']): ?>
                                <div class="small text-muted"><?= e(date('j M Y', strtotime($item['next_maintenance_date']))) ?></div>
                            <?php endif; ?>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td class="text-end">
                        <a href="<?= e(url('equipment_view.php?id=' . $item['id'])) ?>" class="btn btn-sm btn-outline-primary">
                            <i class="bi bi-clipboard-pulse me-1"></i>Details
                        </a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
