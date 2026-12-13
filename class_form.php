<?php
/**
 * Staff page: add a class type (class_form.php) or edit one (class_form.php?id=3).
 * Default capacity and duration pre-fill new sessions; changing them doesn't change sessions already scheduled.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id     = isset($_GET['id']) ? (int) $_GET['id'] : null;
$class  = ['class_name' => '', 'description' => '', 'default_capacity' => '20', 'duration_minutes' => '60'];
$errors = [];

if ($id !== null) {
    $stmt = db()->prepare('SELECT * FROM fitness_classes WHERE id = ?');
    $stmt->execute([$id]);
    $class = $stmt->fetch();
    if (!$class) {
        set_flash('danger', 'Class not found.');
        redirect('classes.php');
    }
}

if (is_post()) {
    foreach (['class_name', 'description', 'default_capacity', 'duration_minutes'] as $field) {
        $class[$field] = post_string($field);
    }

    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    }
    if (mb_strlen($class['class_name']) < 2 || mb_strlen($class['class_name']) > 100) {
        $errors[] = 'Class name must be 2 to 100 characters.';
    }
    if (mb_strlen($class['description']) > 1000) {
        $errors[] = 'Description must be 1000 characters or less.';
    }
    if (!ctype_digit($class['default_capacity']) || (int) $class['default_capacity'] < 1 || (int) $class['default_capacity'] > 500) {
        $errors[] = 'Default capacity must be a whole number from 1 to 500.';
    }
    if (!ctype_digit($class['duration_minutes']) || (int) $class['duration_minutes'] < 5 || (int) $class['duration_minutes'] > 480) {
        $errors[] = 'Duration must be a whole number of minutes from 5 to 480.';
    }
    if (!$errors) {
        $stmt = db()->prepare('SELECT 1 FROM fitness_classes WHERE class_name = ? AND id <> ?');
        $stmt->execute([$class['class_name'], $id ?? 0]);
        if ($stmt->fetchColumn()) {
            $errors[] = 'A class with that name already exists.';
        }
    }

    if (!$errors) {
        $values = [$class['class_name'], $class['description'] === '' ? null : $class['description'],
                   (int) $class['default_capacity'], (int) $class['duration_minutes']];
        try {
            if ($id === null) {
                db()->prepare('INSERT INTO fitness_classes (class_name, description, default_capacity, duration_minutes) VALUES (?, ?, ?, ?)')
                    ->execute($values);
            } else {
                db()->prepare('UPDATE fitness_classes SET class_name = ?, description = ?, default_capacity = ?, duration_minutes = ? WHERE id = ?')
                    ->execute([...$values, $id]);
            }
            set_flash('success', 'Class saved.');
            redirect('classes.php');
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '23000') {
                throw $ex;
            }
            $errors[] = 'A class with that name already exists.';
        }
    }
}

$pageTitle = $id === null ? 'Add Class' : 'Edit Class';
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('schedule.php')) ?>">Schedule</a></li>
        <li class="breadcrumb-item"><a href="<?= e(url('classes.php')) ?>">Class Types</a></li>
        <li class="breadcrumb-item active" aria-current="page"><?= e($pageTitle) ?></li>
    </ol>
</nav>
<h1 class="h3 mb-3"><?= e($pageTitle) ?></h1>

<?php if ($errors): ?>
    <div class="alert alert-danger">
        <ul class="mb-0 ps-3"><?php foreach ($errors as $error): ?><li><?= e($error) ?></li><?php endforeach; ?></ul>
    </div>
<?php endif; ?>

<form method="post" class="needs-validation card border-0 shadow-sm" style="max-width: 720px" novalidate>
    <div class="card-body">
        <?= csrf_field() ?>
        <div class="mb-3">
            <label for="class_name" class="form-label">Class name</label>
            <input type="text" class="form-control" id="class_name" name="class_name" value="<?= e($class['class_name']) ?>"
                   minlength="2" maxlength="100" placeholder="e.g. Morning Yoga" required>
            <div class="invalid-feedback">Please enter a class name.</div>
        </div>
        <div class="row g-3 mb-3">
            <div class="col-sm-6">
                <label for="default_capacity" class="form-label">Default capacity</label>
                <input type="number" class="form-control" id="default_capacity" name="default_capacity"
                       value="<?= e($class['default_capacity']) ?>" min="1" max="500" step="1" required>
                <div class="form-text">Members per session. Can be changed for each session.</div>
                <div class="invalid-feedback">1 to 500.</div>
            </div>
            <div class="col-sm-6">
                <label for="duration_minutes" class="form-label">Duration (minutes)</label>
                <input type="number" class="form-control" id="duration_minutes" name="duration_minutes"
                       value="<?= e($class['duration_minutes']) ?>" min="5" max="480" step="5" required>
                <div class="form-text">Used to fill in the end time of new sessions.</div>
                <div class="invalid-feedback">5 to 480 minutes.</div>
            </div>
        </div>
        <div class="mb-1">
            <label for="description" class="form-label">Description <span class="text-muted small">(optional)</span></label>
            <textarea class="form-control" id="description" name="description" rows="3" maxlength="1000"
                      placeholder="What the class is about, level, what to bring"><?= e($class['description'] ?? '') ?></textarea>
        </div>
        <?php if ($id !== null): ?>
            <div class="form-text">Changes apply to new sessions. Sessions already scheduled keep their own capacity and times.</div>
        <?php endif; ?>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Save Class</button>
        <a href="<?= e(url('classes.php')) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
