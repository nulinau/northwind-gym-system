<?php
/**
 * Manager only: monthly / yearly summary of everything, compared with the previous month / year.
 * Printable (Print / Save as PDF uses the browser; @media print in style.css hides menus and controls).
 *   ?view=month&month=2026-11     ?view=year&year=2026
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_manager();

$view  = ($_GET['view'] ?? '') === 'year' ? 'year' : 'month';
$first = (int) (db()->query('SELECT YEAR(MIN(created_at)) FROM members')->fetchColumn() ?: date('Y'));
$first = min($first, (int) date('Y'));

if ($view === 'year') {
    $year  = (int) ($_GET['year'] ?? date('Y'));
    $year  = max($first, min((int) date('Y'), $year));
    $start = "$year-01-01";
    $end   = ($year + 1) . '-01-01';
    $prevStart = ($year - 1) . '-01-01';
    $title     = (string) $year;
    $prevTitle = (string) ($year - 1);
    $prevLink  = $year > $first ? 'report_summary.php?view=year&year=' . ($year - 1) : null;
    $nextLink  = $year < (int) date('Y') ? 'report_summary.php?view=year&year=' . ($year + 1) : null;
} else {
    $month = is_string($_GET['month'] ?? null) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $_GET['month']) ? $_GET['month'] : date('Y-m');
    $month = max("$first-01", min(date('Y-m'), $month));
    $start = "$month-01";
    $end   = date('Y-m-d', strtotime("$start +1 month"));
    $prevStart = date('Y-m-d', strtotime("$start -1 month"));
    $title     = date('F Y', strtotime($start));
    $prevTitle = date('F', strtotime($prevStart));
    $prevLink  = $month > "$first-01" ? 'report_summary.php?view=month&month=' . date('Y-m', strtotime($prevStart)) : null;
    $nextLink  = $month < date('Y-m') ? 'report_summary.php?view=month&month=' . date('Y-m', strtotime($end)) : null;
}
$isCurrent = $end > date('Y-m-d');   // this month / year isn't over yet

$now  = summary_stats($start, $end);
$prev = summary_stats($prevStart, $start);

// Active members at the end of the range (or today, if the range isn't over yet).
$asOf = $isCurrent ? date('Y-m-d') : date('Y-m-d', strtotime("$end -1 day"));
$stmt = db()->prepare("SELECT COUNT(*) FROM members WHERE status = 'active' AND membership_end >= ?
                          AND (membership_start IS NULL OR membership_start <= ?)");
$stmt->execute([$asOf, $asOf]);
$activeMembers = (int) $stmt->fetchColumn();

// ---- Yearly view: month by month ----
$months = [];
if ($view === 'year') {
    for ($m = 1; $m <= 12; $m++) {
        $months[$m] = ['sales' => 0, 'new_members' => 0, 'bookings' => 0, 'maintenance' => 0];
    }
    $byMonth = function (string $sql, string $key) use (&$months, $start, $end): void {
        $stmt = db()->prepare($sql);
        $stmt->execute([$start, $end]);
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$m, $value]) {
            $months[(int) $m][$key] = $value + 0;
        }
    };
    $byMonth('SELECT MONTH(created_at), SUM(price) FROM membership_history WHERE created_at >= ? AND created_at < ? GROUP BY 1', 'sales');
    $byMonth('SELECT MONTH(created_at), COUNT(*) FROM members WHERE created_at >= ? AND created_at < ? GROUP BY 1', 'new_members');
    $byMonth("SELECT MONTH(s.schedule_date), COUNT(*) FROM bookings b JOIN class_schedules s ON s.id = b.schedule_id
               WHERE b.status <> 'cancelled' AND s.schedule_date >= ? AND s.schedule_date < ? GROUP BY 1", 'bookings');
    $byMonth('SELECT MONTH(maintenance_date), SUM(cost) FROM maintenance_logs WHERE maintenance_date >= ? AND maintenance_date < ? GROUP BY 1', 'maintenance');
    $sales     = array_column($months, 'sales');          // index 0 = January
    $maxSales  = max(1, ...$sales);
    $bestMonth = (int) array_search(max($sales), $sales) + 1;
}

// ---- Highlights: a few plain sentences ----
$vs = $view === 'year' ? "last year ($prevTitle)" : "last month ($prevTitle)";
$highlights = [];
if ($now['sales'] || $prev['sales']) {
    $pct = $prev['sales'] ? (int) round(abs($now['sales'] - $prev['sales']) / $prev['sales'] * 100) : null;
    $highlights[] = match (true) {
        $pct === null                   => ['bi-graph-up-arrow', 'text-success', 'Plan sales: ' . format_rm($now['sales']) . " (none $vs)."],
        $now['sales'] >= $prev['sales'] => ['bi-graph-up-arrow', 'text-success', "Plan sales up $pct% on $vs: " . format_rm($now['sales']) . '.'],
        default                         => ['bi-graph-down-arrow', 'text-danger', "Plan sales down $pct% on $vs: " . format_rm($now['sales']) . '.'],
    };
}
if ($now['new_members']) {
    $highlights[] = ['bi-person-plus', 'text-primary', $now['new_members'] . ' new member' . ($now['new_members'] === 1 ? '' : 's') . ' joined'
        . ($prev['new_members'] ? ' (' . $prev['new_members'] . " $vs)." : '.')];
}
if ($now['top_class']) {
    $highlights[] = ['bi-fire', 'text-warning', "{$now['top_class'][0]} was the most booked class ({$now['top_class'][1]} bookings)."];
}
if ($now['top_trainer']) {
    $highlights[] = ['bi-person-badge', 'text-info', "{$now['top_trainer'][0]} was the most booked trainer ({$now['top_trainer'][1]} bookings)."];
}
if ($now['attendance_rate'] !== null && $now['attendance_rate'] < 80) {
    $highlights[] = ['bi-exclamation-triangle', 'text-danger', "Attendance was only {$now['attendance_rate']}%: many no-shows. Consider reminders."];
}
if ($now['top_repair'] && $now['top_repair'][1] >= 2) {
    $highlights[] = ['bi-wrench-adjustable', 'text-danger', "{$now['top_repair'][0]} needed {$now['top_repair'][1]} repairs. Check if it should be replaced."];
}
if ($view === 'year' && $months[$bestMonth]['sales'] > 0) {
    $highlights[] = ['bi-trophy', 'text-warning', 'Best month for sales: ' . date('F', mktime(0, 0, 0, $bestMonth, 1)) . ' (' . format_rm($months[$bestMonth]['sales']) . ').'];
}

// [label, value, change badge or null, small note]
$chg = fn (string $key, bool $goodWhenUp = true, bool $percent = true) => change_badge($now[$key], $prev[$key], $goodWhenUp, $percent);
$sections = [
    ['Money', 'bi-cash-coin', 'teal', [
        ['Plan sales', format_rm($now['sales']), $chg('sales'), $now['plans_sold'] . ' plans sold'],
        ['Maintenance cost', format_rm($now['maintenance_cost']), $chg('maintenance_cost', false), $now['repairs'] . ' repairs / services'],
        ['Sales − maintenance', format_rm($now['net']), $chg('net'), 'not profit: rent, salaries etc. aren\'t in the system'],
    ]],
    ['Members', 'bi-people', 'blue', [
        ['New members', $now['new_members'], $chg('new_members', true, false), 'joined'],
        ['Renewals', $now['renewals'], $chg('renewals', true, false), 'plans renewed'],
        ['Returning members', $now['returning_rate'] === null ? '—' : $now['returning_rate'] . '%', null, $now['returning'] . ' of ' . $now['buyers'] . ' buyers had bought before'],
        [$isCurrent ? 'Active members now' : 'Active at the end', $activeMembers, null, 'with a valid membership'],
    ]],
    ['Classes', 'bi-calendar-week', 'purple', [
        ['Classes held', $now['held'], $chg('held', true, false), $now['cancelled_classes'] ? $now['cancelled_classes'] . ' cancelled by the gym' : 'none cancelled'],
        ['Bookings', $now['bookings'], $chg('bookings'), $now['cancellations'] . ' cancelled by members'],
        ['Attendance rate', $now['attendance_rate'] === null ? 'Not recorded' : $now['attendance_rate'] . '%', null,
            $now['attendance_rate'] === null ? 'mark attendance on the class roster' : $now['attended'] . ' attended · ' . $now['no_shows'] . ' no-shows'],
        ['Most popular class', $now['top_class'][0] ?? '—', null, $now['top_class'] ? $now['top_class'][1] . ' bookings' : ''],
        ['Top trainer', $now['top_trainer'][0] ?? '—', null, $now['top_trainer'] ? $now['top_trainer'][1] . ' bookings' : ''],
    ]],
    ['Plans & equipment', 'bi-tools', 'amber', [
        ['Most bought plan', $now['top_plan'][0] ?? '—', null, $now['top_plan'] ? $now['top_plan'][1] . ' sold' : ''],
        ['Repairs / services', $now['repairs'], $chg('repairs', false, false), 'maintenance entries logged'],
        ['Most repaired', $now['top_repair'][0] ?? '—', null, $now['top_repair'] ? $now['top_repair'][1] . ' times' : ''],
    ]],
];

$pageTitle = 'Summary report';
require __DIR__ . '/includes/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4 no-print">
    <div>
        <h1 class="h3 mb-1">Reports</h1>
        <p class="text-muted mb-0">How the gym is doing · <i class="bi bi-lock me-1"></i>Manager only</p>
    </div>
</div>
<?= report_tabs('summary') ?>

<!-- Controls: Month / Year, previous / next, pick, print -->
<div class="d-flex flex-wrap align-items-center gap-2 mb-4 no-print">
    <nav class="nav nav-pills report-periods me-2" aria-label="Report type">
        <a class="nav-link <?= $view === 'month' ? 'active' : '' ?>" href="<?= e(url('report_summary.php?view=month')) ?>">Monthly</a>
        <a class="nav-link <?= $view === 'year' ? 'active' : '' ?>" href="<?= e(url('report_summary.php?view=year')) ?>">Yearly</a>
    </nav>
    <div class="btn-group" role="group" aria-label="Previous / next">
        <a class="btn btn-outline-secondary <?= $prevLink ? '' : 'disabled' ?>" href="<?= e(url($prevLink ?? '#')) ?>" aria-label="Previous"><i class="bi bi-chevron-left"></i></a>
        <a class="btn btn-outline-secondary <?= $nextLink ? '' : 'disabled' ?>" href="<?= e(url($nextLink ?? '#')) ?>" aria-label="Next"><i class="bi bi-chevron-right"></i></a>
    </div>
    <form method="get" class="d-flex gap-2">
        <input type="hidden" name="view" value="<?= $view ?>">
        <?php if ($view === 'month'): ?>
            <input type="month" name="month" class="form-control" value="<?= e(substr($start, 0, 7)) ?>"
                   min="<?= $first ?>-01" max="<?= date('Y-m') ?>" aria-label="Month">
        <?php else: ?>
            <select name="year" class="form-select" aria-label="Year">
                <?php for ($y = (int) date('Y'); $y >= $first; $y--): ?>
                    <option value="<?= $y ?>" <?= $y === (int) substr($start, 0, 4) ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        <?php endif; ?>
        <button class="btn btn-outline-primary">Show</button>
    </form>
    <button type="button" class="btn btn-primary ms-md-auto" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print / Save PDF</button>
</div>

<!-- Report header (also the top of the printed page) -->
<div class="report-head mb-4">
    <div class="report-brand"><span class="brand-icon" aria-hidden="true">💪</span> <?= e(strtoupper(APP_NAME)) ?></div>
    <h2 class="display-font mb-0"><?= $view === 'year' ? 'Yearly' : 'Monthly' ?> report · <?= e($title) ?></h2>
    <div class="small text-muted">
        Compared with <?= e($vs) ?><?= $isCurrent ? ' · <strong>in progress</strong>, numbers so far' : '' ?>
        · Generated <?= e(date('j M Y, H:i')) ?> by <?= e($admin['full_name']) ?>
    </div>
</div>

<!-- Highlights -->
<div class="card border-0 shadow-sm mb-4 report-block">
    <div class="card-body">
        <h3 class="h6 text-uppercase text-muted mb-3"><i class="bi bi-stars me-1"></i>Highlights</h3>
        <?php if (!$highlights): ?>
            <p class="text-muted mb-0">Nothing recorded for this period yet.</p>
        <?php else: ?>
            <ul class="list-unstyled mb-0 report-highlights">
                <?php foreach ($highlights as [$icon, $color, $text]): ?>
                    <li><i class="bi <?= $icon ?> <?= $color ?> me-2"></i><?= e($text) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</div>

<!-- The numbers -->
<div class="row g-4 mb-4">
    <?php foreach ($sections as [$heading, $icon, $color, $rows]): ?>
        <div class="col-lg-6">
            <div class="card border-0 shadow-sm h-100 report-block stat-<?= $color ?>">
                <div class="card-body">
                    <h3 class="h6 text-uppercase text-muted mb-3"><span class="report-icon"><i class="bi <?= $icon ?>"></i></span><?= e($heading) ?></h3>
                    <?php foreach ($rows as [$label, $value, $change, $note]): ?>
                        <div class="report-row">
                            <div class="min-w-0">
                                <div class="report-label"><?= e($label) ?></div>
                                <?php if ($note !== ''): ?><div class="small text-muted"><?= e($note) ?></div><?php endif; ?>
                            </div>
                            <div class="text-end">
                                <div class="report-value"><?= e((string) $value) ?></div>
                                <?php if ($change): ?><div class="small fw-semibold <?= $change[1] ?>"><?= e($change[0]) ?></div><?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($view === 'year'): ?>
<!-- Month by month -->
<div class="card border-0 shadow-sm report-block">
    <div class="card-body">
        <h3 class="h6 text-uppercase text-muted mb-3"><i class="bi bi-bar-chart me-1"></i>Plan sales month by month</h3>
        <div class="month-chart" role="img" aria-label="Plan sales for each month of <?= e($title) ?>">
            <?php foreach ($months as $m => $row): ?>
                <div class="month-col <?= $m === $bestMonth && $row['sales'] > 0 ? 'is-best' : '' ?>">
                    <span class="month-amount"><?= $row['sales'] ? e(number_format($row['sales'])) : '' ?></span>
                    <div class="month-bar" style="height: <?= max(2, (int) round($row['sales'] / $maxSales * 100)) ?>%"></div>
                    <span class="month-name"><?= date('M', mktime(0, 0, 0, $m, 1)) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead class="table-light">
                <tr><th>Month</th><th class="text-end">Plan sales</th><th class="text-end">New members</th><th class="text-end">Bookings</th><th class="text-end">Maintenance</th></tr>
            </thead>
            <tbody>
            <?php foreach ($months as $m => $row): ?>
                <tr class="<?= $row === ['sales' => 0, 'new_members' => 0, 'bookings' => 0, 'maintenance' => 0] ? 'text-muted' : '' ?>">
                    <td><a href="<?= e(url('report_summary.php?view=month&month=' . substr($start, 0, 4) . '-' . sprintf('%02d', $m))) ?>"
                           class="text-decoration-none"><?= date('F', mktime(0, 0, 0, $m, 1)) ?></a></td>
                    <td class="text-end"><?= e(format_rm($row['sales'])) ?></td>
                    <td class="text-end"><?= (int) $row['new_members'] ?></td>
                    <td class="text-end"><?= (int) $row['bookings'] ?></td>
                    <td class="text-end"><?= e(format_rm($row['maintenance'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="fw-semibold">
                    <td>Total</td>
                    <td class="text-end"><?= e(format_rm($now['sales'])) ?></td>
                    <td class="text-end"><?= (int) $now['new_members'] ?></td>
                    <td class="text-end"><?= (int) $now['bookings'] ?></td>
                    <td class="text-end"><?= e(format_rm($now['maintenance_cost'])) ?></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
