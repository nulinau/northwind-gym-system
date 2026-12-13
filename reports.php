<?php
/**
 * Manager only: how the gym is doing. Two tabs (?tab=members | equipment), one period (?period=...).
 * Members & Classes tab:
 *   - Most bought membership plans (and sales in RM)   <- membership_history (every assign / renew)
 *   - Returning members (bought a plan more than once)  <- membership_history
 *   - Most booked trainers                              <- bookings in each trainer's sessions (not cancelled)
 * Equipment tab:
 *   - Needs maintenance the most, cost by category     <- maintenance_logs in the period
 *   - Equipment health right now, consider replacing    <- equipment status + all-time maintenance
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_manager();

$periods = ['month' => 'This month', '3months' => 'Last 3 months', 'year' => 'This year', 'all' => 'All time'];
$period  = isset($periods[$_GET['period'] ?? '']) ? $_GET['period'] : 'month';
$tab     = ($_GET['tab'] ?? '') === 'equipment' ? 'equipment' : 'members';
$from    = match ($period) {
    'month'   => date('Y-m-01'),
    '3months' => date('Y-m-d', strtotime('-3 months')),
    'year'    => date('Y-01-01'),
    'all'     => '1970-01-01',
};
$pdo     = db();
$percent = fn (int|float $part, int|float $whole): int => $whole > 0 ? (int) round($part / $whole * 100) : 0;
$plural  = fn (int $n, string $word): string => $n . ' ' . $word . ($n === 1 ? '' : (str_ends_with($word, 's') ? 'es' : 's'));
$link    = fn (array $change): string => url('reports.php?' . http_build_query(array_merge(['tab' => $tab, 'period' => $period], $change)));

// "Consider replacing": an item that keeps needing work or has cost this much (all time).
const REPLACE_AFTER_REPAIRS = 3;
const REPLACE_AFTER_COST    = 500;

if ($tab === 'equipment') {
    // ---- Maintenance in the period ----
    $stmt = $pdo->prepare('SELECT COUNT(*) AS logs, COALESCE(SUM(cost), 0) AS cost FROM maintenance_logs WHERE maintenance_date >= ?');
    $stmt->execute([$from]);
    $totals = $stmt->fetch();

    $stmt = $pdo->prepare(
        'SELECT e.id, e.equipment_code, e.equipment_name, e.status, COUNT(l.id) AS times, SUM(l.cost) AS cost
           FROM maintenance_logs l
           JOIN equipment e ON e.id = l.equipment_id
          WHERE l.maintenance_date >= ?
          GROUP BY e.id
          ORDER BY times DESC, cost DESC
          LIMIT 8'
    );
    $stmt->execute([$from]);
    $mostMaintained = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        "SELECT COALESCE(NULLIF(e.category, ''), 'Uncategorised') AS category, SUM(l.cost) AS cost, COUNT(l.id) AS times
           FROM maintenance_logs l
           JOIN equipment e ON e.id = l.equipment_id
          WHERE l.maintenance_date >= ?
          GROUP BY category
          ORDER BY cost DESC, times DESC"
    );
    $stmt->execute([$from]);
    $byCategory = $stmt->fetchAll();

    // ---- Right now (not affected by the period) ----
    $statusCounts = $pdo->query('SELECT status, COUNT(*) FROM equipment GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $inUse        = array_sum($statusCounts) - ($statusCounts['retired'] ?? 0);
    $service      = ['overdue' => 0, 'due_soon' => 0];
    foreach ($pdo->query('SELECT next_maintenance_date, status FROM equipment') as $row) {
        $alert = service_alert($row['next_maintenance_date'], $row['status']);
        if ($alert && isset($service[$alert[0]])) {
            $service[$alert[0]]++;
        }
    }

    $stmt = $pdo->prepare(
        "SELECT e.id, e.equipment_code, e.equipment_name, e.status, e.purchase_date,
                COUNT(l.id) AS times, COALESCE(SUM(l.cost), 0) AS cost, MAX(l.maintenance_date) AS last_at
           FROM equipment e
           JOIN maintenance_logs l ON l.equipment_id = e.id
          WHERE e.status <> 'retired'
          GROUP BY e.id
         HAVING times >= ? OR cost >= ?
          ORDER BY times DESC, cost DESC"
    );
    $stmt->execute([REPLACE_AFTER_REPAIRS, REPLACE_AFTER_COST]);
    $replace = $stmt->fetchAll();

    $cards = [   // [label, value, icon, colour, note]
        ['Maintenance cost', format_rm($totals['cost']),           'bi-cash-coin',          'teal',   'spent ' . strtolower($periods[$period])],
        ['Maintenance logged', (int) $totals['logs'],               'bi-wrench-adjustable',  'blue',   'repairs + services'],
        ['Out of order now', (int) ($statusCounts['out_of_order'] ?? 0), 'bi-exclamation-octagon', 'red', 'not usable right now'],
        ['Service overdue', $service['overdue'],                     'bi-alarm',              'amber',  $service['due_soon'] . ' more due within 7 days'],
    ];
} else {   // Members & Classes tab

// ---- Plans sold (most bought first) ----
$stmt = $pdo->prepare(
    'SELECT plan_name, COUNT(*) AS sold, SUM(price) AS sales
       FROM membership_history
      WHERE created_at >= ?
      GROUP BY plan_name
      ORDER BY sold DESC, sales DESC'
);
$stmt->execute([$from]);
$plans     = $stmt->fetchAll();
$planSold  = array_sum(array_column($plans, 'sold'));
$planSales = array_sum(array_column($plans, 'sales'));

// ---- Returning members: bought a plan at least twice, and bought again in this period ----
$stmt = $pdo->prepare(
    'SELECT m.id, m.member_code, m.full_name, COUNT(*) AS times, MIN(h.created_at) AS first_at, MAX(h.created_at) AS last_at,
            SUM(h.price) AS spent
       FROM membership_history h
       JOIN members m ON m.id = h.member_id
      GROUP BY m.id
     HAVING COUNT(*) >= 2 AND MAX(h.created_at) >= ?
      ORDER BY times DESC, last_at DESC'
);
$stmt->execute([$from]);
$returning = $stmt->fetchAll();
$stmt = $pdo->prepare('SELECT COUNT(DISTINCT member_id) FROM membership_history WHERE created_at >= ?');
$stmt->execute([$from]);
$payingMembers = (int) $stmt->fetchColumn();

// ---- Trainers by bookings (cancelled bookings don't count) ----
$stmt = $pdo->prepare(
    "SELECT t.id, t.full_name, t.photo, t.specialization,
            COUNT(b.id) AS bookings, COUNT(DISTINCT s.id) AS sessions
       FROM trainers t
       JOIN class_schedules s ON s.trainer_id = t.id AND s.schedule_date >= ?
       JOIN bookings b        ON b.schedule_id = s.id AND b.status <> 'cancelled'
      GROUP BY t.id
      ORDER BY bookings DESC, t.full_name
      LIMIT 8"
);
$stmt->execute([$from]);
$trainers = $stmt->fetchAll();
$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM bookings b JOIN class_schedules s ON s.id = b.schedule_id
      WHERE b.status <> 'cancelled' AND s.schedule_date >= ?"
);
$stmt->execute([$from]);
$totalBookings = (int) $stmt->fetchColumn();

$cards = [   // [label, value, icon, colour, note]
    ['Sales',             format_rm($planSales),  'bi-cash-coin',        'teal',   'from plans sold'],
    ['Plans sold',        $planSold,              'bi-card-checklist',   'blue',   'new + renewals'],
    ['Returning members', count($returning),      'bi-arrow-repeat',     'purple', $payingMembers ? $percent(count($returning), $payingMembers) . '% of paying members' : 'bought a plan again'],
    ['Class bookings',    $totalBookings,         'bi-ticket-perforated', 'amber', 'not counting cancelled'],
];
}

$pageTitle = 'Reports';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1">Reports</h1>
        <p class="text-muted mb-0">How the gym is doing · <i class="bi bi-lock me-1"></i>Manager only</p>
    </div>
    <nav class="nav nav-pills report-periods" aria-label="Report period">
        <?php foreach ($periods as $key => $label): ?>
            <a class="nav-link <?= $key === $period ? 'active' : '' ?>" href="<?= e($link(['period' => $key])) ?>"
               <?= $key === $period ? 'aria-current="page"' : '' ?>><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
</div>

<?= report_tabs($tab, $period) ?>

<!-- Summary -->
<div class="row g-3 mb-4">
    <?php foreach ($cards as [$label, $value, $icon, $color, $note]): ?>
        <div class="col-6 col-lg-3">
            <div class="card stat-card stat-<?= e($color) ?> h-100">
                <div class="card-body">
                    <div class="stat-icon mb-3"><i class="bi <?= e($icon) ?>"></i></div>
                    <div class="stat-number display-font"><?= e((string) $value) ?></div>
                    <div class="fw-semibold mt-1"><?= e($label) ?></div>
                    <div class="text-muted stat-note"><?= e($note) ?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($tab === 'members'): ?>
<div class="row g-4 mb-4">
    <!-- Most bought plans -->
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5 mb-1"><i class="bi bi-trophy me-1 text-warning"></i>Most bought plans</h2>
                <p class="text-muted small mb-3">Plans assigned or renewed · <?= e(strtolower($periods[$period])) ?></p>
                <?php if (!$plans): ?>
                    <div class="empty-state"><i class="bi bi-card-checklist"></i>No plans sold in this period.</div>
                <?php else: $top = (int) $plans[0]['sold']; ?>
                    <?php foreach ($plans as $i => $p): ?>
                        <div class="rb stat-teal">
                            <div class="rb-head">
                                <span class="rb-label"><span class="rb-rank"><?= $i + 1 ?></span><?= e($p['plan_name']) ?>
                                    <?= $i === 0 ? '<span class="badge text-bg-warning ms-1">Top</span>' : '' ?></span>
                                <span class="rb-value"><strong><?= (int) $p['sold'] ?></strong> sold · <?= e(format_rm($p['sales'])) ?></span>
                            </div>
                            <div class="rb-track"><div class="rb-fill" style="width: <?= $percent((int) $p['sold'], $top) ?>%"></div></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Most booked trainers -->
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5 mb-1"><i class="bi bi-person-badge me-1 text-primary"></i>Most booked trainers</h2>
                <p class="text-muted small mb-3">Bookings in their classes · <?= e(strtolower($periods[$period])) ?></p>
                <?php if (!$trainers): ?>
                    <div class="empty-state"><i class="bi bi-person-badge"></i>No trainer bookings in this period.</div>
                <?php else: $top = (int) $trainers[0]['bookings']; ?>
                    <?php foreach ($trainers as $i => $t): ?>
                        <div class="rb stat-purple">
                            <div class="rb-head">
                                <span class="rb-label">
                                    <?= trainer_avatar($t, 26) ?>
                                    <span class="text-truncate"><?= e($t['full_name']) ?></span>
                                    <?= $i === 0 ? '<span class="badge text-bg-warning ms-1">Top</span>' : '' ?>
                                </span>
                                <span class="rb-value"><strong><?= (int) $t['bookings'] ?></strong> <?= (int) $t['bookings'] === 1 ? 'booking' : 'bookings' ?>
                                    · <?= e($plural((int) $t['sessions'], 'class')) ?></span>
                            </div>
                            <div class="rb-track"><div class="rb-fill" style="width: <?= $percent((int) $t['bookings'], $top) ?>%"></div></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Returning members -->
<div class="card border-0 shadow-sm">
    <div class="card-body pb-2">
        <h2 class="h5 mb-1"><i class="bi bi-arrow-repeat me-1 text-success"></i>Returning members</h2>
        <p class="text-muted small mb-0">Members who bought a plan more than once (renewed or came back), and bought again <?= e(strtolower($periods[$period])) ?>.</p>
    </div>
    <?php if (!$returning): ?>
        <div class="empty-state"><i class="bi bi-arrow-repeat"></i>No returning members in this period yet.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr><th>#</th><th>Member</th><th>Times bought</th><th>First plan</th><th>Latest plan</th><th class="text-end">Total spent</th></tr>
                </thead>
                <tbody>
                <?php foreach ($returning as $i => $r): ?>
                    <tr>
                        <td class="text-muted"><?= $i + 1 ?></td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <?= trainer_avatar(['full_name' => $r['full_name']], 32) ?>
                                <div>
                                    <a href="<?= e(url('member_view.php?id=' . $r['id'])) ?>" class="fw-semibold text-decoration-none"><?= e($r['full_name']) ?></a>
                                    <div class="small text-muted"><?= e($r['member_code']) ?></div>
                                </div>
                            </div>
                        </td>
                        <td><span class="badge text-bg-success"><?= (int) $r['times'] ?> times</span></td>
                        <td class="small text-nowrap"><?= e(date('j M Y', strtotime($r['first_at']))) ?></td>
                        <td class="small text-nowrap"><?= e(date('j M Y', strtotime($r['last_at']))) ?></td>
                        <td class="text-end text-nowrap"><?= e(format_rm($r['spent'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php else: /* ===================== Equipment tab ===================== */ ?>
<div class="row g-4 mb-4">
    <!-- Needs maintenance the most -->
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5 mb-1"><i class="bi bi-wrench-adjustable me-1 text-danger"></i>Needs maintenance the most</h2>
                <p class="text-muted small mb-3">Times repaired or serviced · <?= e(strtolower($periods[$period])) ?></p>
                <?php if (!$mostMaintained): ?>
                    <div class="empty-state"><i class="bi bi-check2-circle"></i>No maintenance logged in this period.</div>
                <?php else: $top = (int) $mostMaintained[0]['times']; ?>
                    <?php foreach ($mostMaintained as $i => $m): ?>
                        <div class="rb stat-red">
                            <div class="rb-head">
                                <span class="rb-label"><span class="rb-rank"><?= $i + 1 ?></span>
                                    <a href="<?= e(url('equipment_view.php?id=' . $m['id'])) ?>" class="text-truncate text-reset text-decoration-none"><?= e($m['equipment_name']) ?></a>
                                    <span class="text-muted small fw-normal"><?= e($m['equipment_code']) ?></span></span>
                                <span class="rb-value"><strong><?= e($plural((int) $m['times'], 'time')) ?></strong> · <?= e(format_rm($m['cost'])) ?></span>
                            </div>
                            <div class="rb-track"><div class="rb-fill" style="width: <?= $percent((int) $m['times'], $top) ?>%"></div></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Cost by category -->
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5 mb-1"><i class="bi bi-pie-chart me-1 text-info"></i>Maintenance cost by category</h2>
                <p class="text-muted small mb-3">Where the repair money goes · <?= e(strtolower($periods[$period])) ?></p>
                <?php if (!$byCategory): ?>
                    <div class="empty-state"><i class="bi bi-cash-coin"></i>No maintenance costs in this period.</div>
                <?php else: $top = max(1, (float) $byCategory[0]['cost']); ?>
                    <?php foreach ($byCategory as $c): ?>
                        <div class="rb stat-blue">
                            <div class="rb-head">
                                <span class="rb-label"><?= e($c['category']) ?></span>
                                <span class="rb-value"><strong><?= e(format_rm($c['cost'])) ?></strong> · <?= e($plural((int) $c['times'], 'job')) ?></span>
                            </div>
                            <div class="rb-track"><div class="rb-fill" style="width: <?= $percent((float) $c['cost'], $top) ?>%"></div></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Equipment health right now -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2 mb-3">
            <h2 class="h5 mb-0"><i class="bi bi-heart-pulse me-1 text-success"></i>Equipment health right now</h2>
            <span class="text-muted small"><?= e($plural($inUse, 'item')) ?> in use<?= !empty($statusCounts['retired']) ? ' · ' . (int) $statusCounts['retired'] . ' retired' : '' ?></span>
        </div>
        <?php if (!$inUse): ?>
            <div class="empty-state"><i class="bi bi-tools"></i>No equipment added yet.</div>
        <?php else: ?>
            <?php $segments = [['operational', 'Operational', 'success'], ['under_maintenance', 'Under maintenance', 'warning'], ['out_of_order', 'Out of order', 'danger']]; ?>
            <div class="health-bar mb-3" role="img"
                 aria-label="<?= e(implode(', ', array_map(fn ($s) => ($statusCounts[$s[0]] ?? 0) . ' ' . strtolower($s[1]), $segments))) ?>">
                <?php foreach ($segments as [$key, $label, $color]): if (empty($statusCounts[$key])) continue; ?>
                    <div class="bg-<?= $color ?>" style="width: <?= $percent((int) $statusCounts[$key], $inUse) ?>%" title="<?= e($label) ?>"></div>
                <?php endforeach; ?>
            </div>
            <div class="d-flex flex-wrap gap-3 small">
                <?php foreach ($segments as [$key, $label, $color]): ?>
                    <span><span class="health-dot bg-<?= $color ?>"></span><strong><?= (int) ($statusCounts[$key] ?? 0) ?></strong> <?= e($label) ?></span>
                <?php endforeach; ?>
                <span class="ms-sm-auto">
                    <a href="<?= e(url('equipment.php?service=overdue')) ?>" class="text-danger"><i class="bi bi-alarm me-1"></i><?= (int) $service['overdue'] ?> service overdue</a>
                    · <a href="<?= e(url('equipment.php?service=due_soon')) ?>" class="text-warning-emphasis"><?= (int) $service['due_soon'] ?> due soon</a>
                </span>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Consider replacing -->
<div class="card border-0 shadow-sm">
    <div class="card-body pb-2">
        <h2 class="h5 mb-1"><i class="bi bi-arrow-left-right me-1 text-warning"></i>Consider replacing</h2>
        <p class="text-muted small mb-0">Equipment repaired <?= REPLACE_AFTER_REPAIRS ?>+ times or costing <?= e(format_rm(REPLACE_AFTER_COST)) ?>+ in
            maintenance so far (all time). It may be cheaper to buy new.</p>
    </div>
    <?php if (!$replace): ?>
        <div class="empty-state"><i class="bi bi-hand-thumbs-up"></i>Nothing to replace. All equipment is holding up well.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr><th>Equipment</th><th>Status</th><th>Times maintained</th><th>Spent</th><th>Bought</th><th>Last maintenance</th></tr>
                </thead>
                <tbody>
                <?php foreach ($replace as $r): ?>
                    <tr>
                        <td>
                            <a href="<?= e(url('equipment_view.php?id=' . $r['id'])) ?>" class="fw-semibold text-decoration-none"><?= e($r['equipment_name']) ?></a>
                            <div class="small text-muted"><?= e($r['equipment_code']) ?></div>
                        </td>
                        <td><?= equipment_status_badge($r['status']) ?></td>
                        <td><?= (int) $r['times'] >= REPLACE_AFTER_REPAIRS ? '<strong class="text-danger">' . (int) $r['times'] . '</strong>' : (int) $r['times'] ?></td>
                        <td class="text-nowrap"><?= (float) $r['cost'] >= REPLACE_AFTER_COST ? '<strong class="text-danger">' . e(format_rm($r['cost'])) . '</strong>' : e(format_rm($r['cost'])) ?></td>
                        <td class="small text-nowrap">
                            <?php if ($r['purchase_date']):
                                $years = (int) (new DateTimeImmutable($r['purchase_date']))->diff(new DateTimeImmutable('today'))->y; ?>
                                <?= e(date('M Y', strtotime($r['purchase_date']))) ?>
                                <span class="text-muted">(<?= $years ? e($plural($years, 'yr')) : 'under 1 yr' ?>)</span>
                            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                        </td>
                        <td class="small text-nowrap"><?= e(date('j M Y', strtotime($r['last_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
