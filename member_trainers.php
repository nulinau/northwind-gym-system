<?php
/**
 * Member page: trainer profiles and each trainer's upcoming classes (FR_5.4 member side / FR_5.5).
 *   member_trainers.php             all active trainers
 *   member_trainers.php?spec=Yoga   one specialisation
 * Members never see trainer email or phone.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$member = require_member();
$spec   = trim((string) ($_GET['spec'] ?? ''));

$trainers = db()->query(
    "SELECT id, full_name, specialization, bio, photo FROM trainers WHERE status = 'active' ORDER BY full_name"
)->fetchAll();

// Specialisation filter buttons: only worth showing with 4+ trainers and 2+ specialisations.
$specs = array_values(array_unique(array_filter(array_column($trainers, 'specialization'))));
sort($specs);
$showFilter = count($trainers) >= 4 && count($specs) > 1;
if ($spec !== '' && in_array($spec, $specs, true)) {
    $trainers = array_values(array_filter($trainers, fn ($t) => $t['specialization'] === $spec));
} else {
    $spec = '';
}

// Upcoming, not-cancelled classes of these trainers, soonest first; the cards show the next 3 each.
// ponytail: 500 sessions max across all trainers; plenty for a gym timetable.
$upcoming = [];
if ($trainers) {
    $ids  = array_column($trainers, 'id');
    $stmt = db()->prepare(
        'SELECT s.id, s.trainer_id, s.schedule_date, s.start_time, s.end_time, s.capacity, c.class_name,
                ' . SPOTS_TAKEN_SQL . " AS taken
           FROM class_schedules s
           JOIN fitness_classes c ON c.id = s.class_id
           LEFT JOIN bookings b   ON b.schedule_id = s.id
          WHERE s.status = 'scheduled' AND TIMESTAMP(s.schedule_date, s.start_time) > ?
            AND s.trainer_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')
          GROUP BY s.id
          ORDER BY s.schedule_date, s.start_time
          LIMIT 500'
    );
    $stmt->execute([date('Y-m-d H:i:s'), ...$ids]);
    foreach ($stmt->fetchAll() as $s) {
        $upcoming[$s['trainer_id']][] = $s;
    }
}

$pageTitle = 'Our Trainers';
require __DIR__ . '/includes/header.php';
?>
<div class="mb-3">
    <h1 class="h3 mb-1">Our Trainers</h1>
    <p class="text-muted mb-0">Meet the team and see when they're teaching next.</p>
</div>

<?php if ($showFilter): ?>
    <div class="d-flex flex-nowrap gap-2 overflow-auto pb-2 mb-3">
        <a href="<?= e(url('member_trainers.php')) ?>" class="btn btn-sm text-nowrap <?= $spec === '' ? 'btn-member' : 'btn-outline-secondary' ?>">All</a>
        <?php foreach ($specs as $s): ?>
            <a href="<?= e(url('member_trainers.php?spec=' . urlencode($s))) ?>"
               class="btn btn-sm text-nowrap <?= $spec === $s ? 'btn-member' : 'btn-outline-secondary' ?>"><?= e($s) ?></a>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if (!$trainers): ?>
    <div class="card border-0 shadow-sm member-card">
        <div class="card-body text-center py-5 text-muted">No trainers to show yet.</div>
    </div>
<?php endif; ?>

<div class="row g-4">
    <?php foreach ($trainers as $t): $classes = $upcoming[$t['id']] ?? []; ?>
        <div class="col-md-6 col-xl-4">
            <div class="card border-0 shadow-sm member-card h-100">
                <div class="card-body d-flex flex-column">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <?= trainer_avatar($t, 88) ?>
                        <div>
                            <h2 class="h5 mb-1"><?= e($t['full_name']) ?></h2>
                            <?php if ($t['specialization']): ?>
                                <span class="badge rounded-pill bg-success-subtle text-success-emphasis"><?= e($t['specialization']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($t['bio']): ?>
                        <p class="small text-muted mb-3"><?= nl2br(e(mb_strimwidth($t['bio'], 0, 220, '…'))) ?></p>
                    <?php endif; ?>

                    <h3 class="h6 text-uppercase text-muted small mb-2 mt-auto">Next classes</h3>
                    <?php if (!$classes): ?>
                        <p class="small text-muted mb-3">No upcoming classes scheduled.</p>
                    <?php else: ?>
                        <ul class="list-unstyled small mb-3">
                            <?php foreach (array_slice($classes, 0, 3) as $c): $left = max(0, (int) $c['capacity'] - (int) $c['taken']); ?>
                                <li class="d-flex justify-content-between gap-2 py-1 border-bottom">
                                    <span>
                                        <span class="fw-semibold"><?= e(date('D j M', strtotime($c['schedule_date']))) ?></span>
                                        <?= e(hm($c['start_time'])) ?> · <?= e($c['class_name']) ?>
                                    </span>
                                    <span class="text-nowrap <?= $left === 0 ? 'text-danger' : 'text-muted' ?>"><?= $left === 0 ? 'Full' : "$left left" ?></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>

                    <a href="<?= e(url('member_schedule.php?trainer=' . $t['id'])) ?>" class="btn btn-member btn-sm w-100 <?= $classes ? '' : 'disabled' ?>">
                        <i class="bi bi-calendar-plus me-1"></i><?= e($classes ? 'View all & book' . (count($classes) > 3 ? ' (' . count($classes) . ')' : '') : 'No classes to book') ?>
                    </a>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
