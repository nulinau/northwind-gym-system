<?php
/**
 * Staff page: add equipment (equipment_form.php) or edit it (equipment_form.php?id=3).
 * After it is added, status only changes through maintenance entries or Retire,
 * so the maintenance history always explains the current status.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id     = isset($_GET['id']) ? (int) $_GET['id'] : null;
$item   = ['equipment_name' => '', 'category' => '', 'location' => '', 'purchase_date' => '',
           'status' => 'operational', 'next_maintenance_date' => ''];
$errors = [];

if ($id !== null) {
    $stmt = db()->prepare('SELECT * FROM equipment WHERE id = ?');
    $stmt->execute([$id]);
    $item = $stmt->fetch();
    if (!$item) {
        set_flash('danger', 'Equipment not found.');
        redirect('equipment.php');
    }
}

// The name is "<type> <brand/model>": the type comes from EQUIPMENT_TYPES, so only real equipment can be added.
// An older item whose name doesn't start with a known type must get a type the next time it's edited.
[$item['category'], $item['type'], $item['model']] = equipment_type_of($item['equipment_name']) ?? [$item['category'], '', ''];
$oldName = $id !== null && $item['type'] === '' ? $item['equipment_name'] : null;

if (is_post()) {
    foreach (['type', 'model', 'location', 'purchase_date', 'next_maintenance_date'] as $field) {
        $item[$field] = post_string($field);
    }
    if ($id === null) {
        $item['status'] = post_string('status');
    }

    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    }
    $item['category'] = null;
    foreach (EQUIPMENT_TYPES as $category => $types) {
        if (in_array($item['type'], $types, true)) {
            $item['category'] = $category;
        }
    }
    if ($item['category'] === null) {
        $errors[] = 'Please choose the equipment type from the list.';
    }
    if (mb_strlen($item['model']) > 60 || !preg_match('~^[\p{L}\p{N} .,&+()/#-]*$~u', $item['model'])) {
        $errors[] = 'Brand / model can be up to 60 letters, numbers, spaces and . , & + ( ) / # -';
    }
    $item['equipment_name'] = trim($item['type'] . ' ' . $item['model']);
    if (mb_strlen($item['location']) > 100) {
        $errors[] = 'Location must be 100 characters or less.';
    }
    if ($item['purchase_date'] !== '' && (!is_valid_date($item['purchase_date']) || $item['purchase_date'] > date('Y-m-d'))) {
        $errors[] = 'Purchase date must be a valid date, not in the future.';
    }
    if ($item['next_maintenance_date'] !== '' && !is_valid_date($item['next_maintenance_date'])) {
        $errors[] = 'Next service date is not a valid date.';
    }
    if ($id === null && (!isset(EQUIPMENT_STATUSES[$item['status']]) || $item['status'] === 'retired')) {
        $errors[] = 'Please choose a valid starting status.';
    }

    if (!$errors) {
        $values = [
            $item['equipment_name'], $item['category'],
            $item['location'] === '' ? null : $item['location'],
            $item['purchase_date'] === '' ? null : $item['purchase_date'],
            $item['next_maintenance_date'] === '' ? null : $item['next_maintenance_date'],
        ];
        $pdo = db();
        if ($id === null) {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO equipment (equipment_name, category, location, purchase_date, next_maintenance_date, status, equipment_code)
                           VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([...$values, $item['status'], 'TMP-' . bin2hex(random_bytes(6))]);
            $id = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE equipment SET equipment_code = ? WHERE id = ?')->execute([sprintf('EQ-%04d', $id), $id]);
            $pdo->commit();
        } else {
            $pdo->prepare('UPDATE equipment SET equipment_name = ?, category = ?, location = ?, purchase_date = ?, next_maintenance_date = ?
                            WHERE id = ?')
                ->execute([...$values, $id]);
        }
        set_flash('success', 'Equipment saved.');
        redirect('equipment_view.php?id=' . $id);
    }
}

$pageTitle = $id === null ? 'Add Equipment' : 'Edit Equipment';
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('equipment.php')) ?>">Equipment</a></li>
        <?php if ($id !== null): ?>
            <li class="breadcrumb-item"><a href="<?= e(url('equipment_view.php?id=' . $id)) ?>"><?= e($item['equipment_code']) ?></a></li>
        <?php endif; ?>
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
        <?php if ($oldName !== null): ?>
            <div class="alert alert-warning small py-2">
                <i class="bi bi-exclamation-triangle me-1"></i>Old name <strong><?= e($oldName) ?></strong> isn't a known equipment type.
                Please choose the type below.
            </div>
        <?php endif; ?>
        <div class="row g-3 mb-3">
            <div class="col-sm-6">
                <label for="type" class="form-label">Equipment type</label>
                <select class="form-select" id="type" name="type" required>
                    <option value="">Choose equipment…</option>
                    <?php foreach (EQUIPMENT_TYPES as $category => $types): ?>
                        <optgroup label="<?= e($category) ?>">
                            <?php foreach ($types as $type): ?>
                                <option value="<?= e($type) ?>" <?= $item['type'] === $type ? 'selected' : '' ?>><?= e($type) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">The category is set from the type.</div>
                <div class="invalid-feedback">Please choose the equipment type.</div>
            </div>
            <div class="col-sm-6">
                <label for="model" class="form-label">Brand / model <span class="text-muted small">(optional)</span></label>
                <input type="text" class="form-control" id="model" name="model"
                       value="<?= e($item['model']) ?>" maxlength="60" placeholder="e.g. Life Fitness T5, or #2">
                <div class="form-text">Saved as e.g. "Treadmill Life Fitness T5".</div>
            </div>
            <div class="col-sm-6">
                <label for="location" class="form-label">Location <span class="text-muted small">(optional)</span></label>
                <input type="text" class="form-control" id="location" name="location"
                       value="<?= e($item['location'] ?? '') ?>" maxlength="100" placeholder="e.g. Cardio area, Level 1">
            </div>
            <div class="col-sm-6">
                <label for="purchase_date" class="form-label">Purchase date <span class="text-muted small">(optional)</span></label>
                <input type="date" class="form-control" id="purchase_date" name="purchase_date"
                       value="<?= e($item['purchase_date'] ?? '') ?>" max="<?= e(date('Y-m-d')) ?>">
            </div>
            <div class="col-sm-6">
                <label for="next_maintenance_date" class="form-label">Next service due <span class="text-muted small">(optional)</span></label>
                <input type="date" class="form-control" id="next_maintenance_date" name="next_maintenance_date"
                       value="<?= e($item['next_maintenance_date'] ?? '') ?>">
            </div>
        </div>
        <?php if ($id === null): ?>
            <div class="mb-1">
                <label for="status" class="form-label">Current status</label>
                <select class="form-select" id="status" name="status" style="max-width: 320px">
                    <?php foreach (EQUIPMENT_STATUSES as $key => [$label]): if ($key === 'retired') continue; ?>
                        <option value="<?= e($key) ?>" <?= $item['status'] === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">After this, the status is updated by logging maintenance.</div>
            </div>
        <?php else: ?>
            <p class="mb-0">Status: <?= equipment_status_badge($item['status']) ?>
                <span class="text-muted small ms-1">Changed by logging maintenance on the equipment page.</span></p>
        <?php endif; ?>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Save Equipment</button>
        <a href="<?= e(url($id === null ? 'equipment.php' : 'equipment_view.php?id=' . $id)) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
