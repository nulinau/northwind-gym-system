<?php
/**
 * Staff page: add a class session (schedule_form.php, optional ?date=2026-11-24)
 * or edit one (schedule_form.php?id=12).
 * - Only sessions that haven't started can be edited; cancelled sessions can't be edited.
 * - Trainer is optional, must be active, and can't teach two overlapping sessions (FR_5.3).
 * - Capacity can't go below the number of members already booked.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id      = isset($_GET['id']) ? (int) $_GET['id'] : null;
$today   = date('Y-m-d');
$session = ['class_id' => '', 'trainer_id' => '', 'room' => '', 'capacity' => '', 'start_time' => '', 'end_time' => '',
            'schedule_date' => is_string($_GET['date'] ?? null) && is_valid_date($_GET['date']) && $_GET['date'] >= $today ? $_GET['date'] : $today];
$taken   = 0;
$errors  = [];

if ($id !== null) {
    $stmt = db()->prepare(
        'SELECT s.*, ' . SPOTS_TAKEN_SQL . ' AS taken
           FROM class_schedules s LEFT JOIN bookings b ON b.schedule_id = s.id
          WHERE s.id = ? GROUP BY s.id'
    );
    $stmt->execute([$id]);
    $session = $stmt->fetch();
    if (!$session) {
        set_flash('danger', 'Class session not found.');
        redirect('schedule.php');
    }
    if ($session['status'] === 'cancelled' || session_started($session)) {
        set_flash('warning', 'This session has started or was cancelled, so it can no longer be edited.');
        redirect('schedule.php');
    }
    $taken     = (int) $session['taken'];
    $original  = $session;
    $session['start_time'] = hm($session['start_time']);
    $session['end_time']   = hm($session['end_time']);
}

// Dropdowns: active ones, plus the current choice when editing (so it isn't silently dropped).
$classes = db()->prepare(
    "SELECT id, class_name, default_capacity, duration_minutes, status FROM fitness_classes
      WHERE status = 'active' OR id = ? ORDER BY class_name"
);
$classes->execute([$original['class_id'] ?? 0]);
$classes = array_column($classes->fetchAll(), null, 'id');

$trainers = db()->prepare(
    "SELECT id, full_name, specialization, status FROM trainers
      WHERE status = 'active' OR id = ? ORDER BY full_name"
);
$trainers->execute([$original['trainer_id'] ?? 0]);
$trainers = array_column($trainers->fetchAll(), null, 'id');

if (is_post()) {
    foreach (['class_id', 'trainer_id', 'schedule_date', 'start_time', 'end_time', 'room', 'capacity'] as $field) {
        $session[$field] = post_string($field);
    }
    $classId   = (int) $session['class_id'];
    $trainerId = $session['trainer_id'] === '' ? null : (int) $session['trainer_id'];

    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    }
    if (!isset($classes[$classId])
        || ($classes[$classId]['status'] !== 'active' && $classId !== (int) ($original['class_id'] ?? 0))) {
        $errors[] = 'Please choose an active class.';
    }
    if (!is_valid_date($session['schedule_date'])) {
        $errors[] = 'Please choose a valid date.';
    } elseif (is_valid_time($session['start_time'])
              && $session['schedule_date'] . ' ' . $session['start_time'] . ':00' <= date('Y-m-d H:i:s')) {
        $errors[] = 'The session must start in the future.';
    }
    if (!is_valid_time($session['start_time']) || !is_valid_time($session['end_time'])) {
        $errors[] = 'Please enter a valid start and end time.';
    } elseif ($session['end_time'] <= $session['start_time']) {
        $errors[] = 'End time must be after the start time (sessions can\'t run past midnight).';
    }
    if (mb_strlen($session['room']) > 50) {
        $errors[] = 'Room must be 50 characters or less.';
    }
    if (!ctype_digit($session['capacity']) || (int) $session['capacity'] < 1 || (int) $session['capacity'] > 500) {
        $errors[] = 'Capacity must be a whole number from 1 to 500.';
    } elseif ((int) $session['capacity'] < $taken) {
        $errors[] = "Capacity can't be less than the $taken member(s) already booked.";
    }
    if ($trainerId !== null && !isset($trainers[$trainerId])) {
        $errors[] = 'Please choose an active trainer.';
    }

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        // Lock the trainer so a deactivation or another booking of them can't slip in between the check and the save.
        if ($trainerId !== null) {
            $lock = $pdo->prepare('SELECT status FROM trainers WHERE id = ? FOR UPDATE');
            $lock->execute([$trainerId]);
            if ($lock->fetchColumn() !== 'active') {
                $errors[] = 'That trainer has been deactivated. Please choose another trainer.';
            } elseif ($clash = trainer_clash($trainerId, $session['schedule_date'], $session['start_time'], $session['end_time'], $id)) {
                $errors[] = sprintf('%s is already teaching %s from %s to %s on that day. Choose another time or trainer.',
                    $trainers[$trainerId]['full_name'], $clash['class_name'], hm($clash['start_time']), hm($clash['end_time']));
            }
        }

        if ($errors) {
            $pdo->rollBack();
        } else {
            $values = [$classId, $trainerId, $session['schedule_date'], $session['start_time'], $session['end_time'],
                       $session['room'] === '' ? null : $session['room'], (int) $session['capacity']];
            if ($id === null) {
                $pdo->prepare('INSERT INTO class_schedules (class_id, trainer_id, schedule_date, start_time, end_time, room, capacity)
                               VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute($values);
            } else {
                $pdo->prepare("UPDATE class_schedules
                                  SET class_id = ?, trainer_id = ?, schedule_date = ?, start_time = ?, end_time = ?, room = ?, capacity = ?
                                WHERE id = ? AND status = 'scheduled'")
                    ->execute([...$values, $id]);
            }
            $pdo->commit();
            set_flash('success', 'Session saved' . ($trainerId === null ? ' without a trainer. Remember to assign one.' : '.'));
            redirect('schedule.php?date=' . $session['schedule_date']);
        }
    }
}

$pageTitle = $id === null ? 'Add Session' : 'Edit Session';
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('schedule.php')) ?>">Schedule</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= e($pageTitle) ?></li>
    </ol>
</nav>
<h1 class="h3 mb-3"><?= e($pageTitle) ?></h1>

<?php if (!$classes): ?>
    <div class="alert alert-warning">
        There are no active classes yet. <a href="<?= e(url('class_form.php')) ?>" class="alert-link">Add a class</a> (e.g. Morning Yoga) first.
    </div>
<?php endif; ?>

<?php if ($errors): ?>
    <div class="alert alert-danger">
        <ul class="mb-0 ps-3"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<form method="post" class="needs-validation card border-0 shadow-sm" style="max-width: 720px" novalidate>
    <div class="card-body">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label for="class_id" class="form-label">Class</label>
            <select class="form-select" id="class_id" name="class_id" required>
                <option value="">— Choose a class —</option>
                <?php foreach ($classes as $c): ?>
                    <option value="<?= (int) $c['id'] ?>" data-capacity="<?= (int) $c['default_capacity'] ?>"
                            data-duration="<?= (int) $c['duration_minutes'] ?>"
                            <?= (string) $c['id'] === (string) $session['class_id'] ? 'selected' : '' ?>>
                        <?= e($c['class_name']) ?> (<?= (int) $c['duration_minutes'] ?> min)<?= $c['status'] !== 'active' ? ' — deactivated' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <div class="form-text">Choosing a class fills in its usual capacity and end time. You can change them.</div>
            <div class="invalid-feedback">Please choose a class.</div>
        </div>
        <div class="row g-3 mb-3">
            <div class="col-sm-4">
                <label for="schedule_date" class="form-label">Date</label>
                <input type="date" class="form-control" id="schedule_date" name="schedule_date"
                       value="<?= e($session['schedule_date']) ?>" min="<?= e($today) ?>" required>
            </div>
            <div class="col-6 col-sm-4">
                <label for="start_time" class="form-label">Start time</label>
                <input type="time" class="form-control" id="start_time" name="start_time" value="<?= e($session['start_time']) ?>" required>
            </div>
            <div class="col-6 col-sm-4">
                <label for="end_time" class="form-label">End time</label>
                <input type="time" class="form-control" id="end_time" name="end_time" value="<?= e($session['end_time']) ?>" required>
            </div>
            <div class="col-sm-6">
                <label for="room" class="form-label">Room <span class="text-muted small">(optional)</span></label>
                <input type="text" class="form-control" id="room" name="room" value="<?= e($session['room'] ?? '') ?>"
                       maxlength="50" placeholder="e.g. Studio A">
            </div>
            <div class="col-sm-6">
                <label for="capacity" class="form-label">Capacity</label>
                <input type="number" class="form-control" id="capacity" name="capacity" value="<?= e($session['capacity']) ?>"
                       min="<?= max(1, $taken) ?>" max="500" step="1" required>
                <?php if ($taken): ?><div class="form-text"><?= $taken ?> member(s) already booked.</div><?php endif; ?>
                <div class="invalid-feedback">1 to 500<?= $taken ? ", and at least $taken" : '' ?>.</div>
            </div>
        </div>
        <div class="mb-1">
            <label for="trainer_id" class="form-label">Trainer <span class="text-muted small">(optional)</span></label>
            <select class="form-select" id="trainer_id" name="trainer_id">
                <option value="">— No trainer yet —</option>
                <?php foreach ($trainers as $t): ?>
                    <option value="<?= (int) $t['id'] ?>" <?= (string) $t['id'] === (string) $session['trainer_id'] ? 'selected' : '' ?>>
                        <?= e($t['full_name']) ?><?= $t['specialization'] ? ' — ' . e($t['specialization']) : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <div class="form-text">Only active trainers are listed. A trainer can't be booked for two sessions at the same time.</div>
        </div>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary" <?= $classes ? '' : 'disabled' ?>><i class="bi bi-save me-1"></i>Save Session</button>
        <a href="<?= e(url('schedule.php')) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>

<script>
// Fill capacity and end time from the chosen class's defaults (staff can still change them).
(() => {
    const cls = document.getElementById('class_id'), start = document.getElementById('start_time'),
          end = document.getElementById('end_time'), cap = document.getElementById('capacity');
    const fill = (classChanged) => {
        const opt = cls.selectedOptions[0];
        if (!opt || !opt.dataset.duration) return;
        if (classChanged) cap.value = opt.dataset.capacity;
        if (!start.value) return;
        const [h, m] = start.value.split(':').map(Number);
        const mins = h * 60 + m + Number(opt.dataset.duration);
        if (mins < 24 * 60) end.value = String(Math.floor(mins / 60)).padStart(2, '0') + ':' + String(mins % 60).padStart(2, '0');
    };
    cls.addEventListener('change', () => fill(true));
    start.addEventListener('change', () => fill(false));
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
