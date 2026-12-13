<?php
/**
 * Staff page: add a plan (plan_form.php) or edit one (plan_form.php?id=3).
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

$id     = isset($_GET['id']) ? (int) $_GET['id'] : null;
$plan   = ['plan_name' => '', 'duration_days' => '30', 'price' => '', 'description' => ''];
$errors = [];

if ($id !== null) {
    $stmt = db()->prepare('SELECT * FROM membership_plans WHERE id = ?');
    $stmt->execute([$id]);
    $plan = $stmt->fetch();
    if (!$plan) {
        set_flash('danger', 'Plan not found.');
        redirect('plans.php');
    }
}

if (is_post()) {
    $plan = array_merge($plan, [
        'plan_name'     => post_string('plan_name'),
        'duration_days' => post_string('duration_days'),
        'price'         => post_string('price'),
        'description'   => post_string('description'),
    ]);

    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    }
    if (mb_strlen($plan['plan_name']) < 2 || mb_strlen($plan['plan_name']) > 100) {
        $errors[] = 'Plan name must be 2 to 100 characters.';
    }
    if (!ctype_digit($plan['duration_days']) || (int) $plan['duration_days'] < 1 || (int) $plan['duration_days'] > 3650) {
        $errors[] = 'Duration must be a whole number of days between 1 and 3650.';
    }
    if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $plan['price'])) {
        $errors[] = 'Price must be a number in RM with up to 2 decimals, e.g. 120 or 120.50.';
    }
    if (mb_strlen($plan['description']) > 1000) {
        $errors[] = 'Description must be 1000 characters or less.';
    }
    if (!$errors) {
        $stmt = db()->prepare('SELECT 1 FROM membership_plans WHERE plan_name = ? AND id <> ?');
        $stmt->execute([$plan['plan_name'], $id ?? 0]);
        if ($stmt->fetchColumn()) {
            $errors[] = 'A plan with that name already exists.';
        }
    }

    if (!$errors) {
        $values = [$plan['plan_name'], (int) $plan['duration_days'], $plan['price'],
                   $plan['description'] === '' ? null : $plan['description']];
        try {
            if ($id === null) {
                db()->prepare('INSERT INTO membership_plans (plan_name, duration_days, price, description) VALUES (?, ?, ?, ?)')
                    ->execute($values);
            } else {
                db()->prepare('UPDATE membership_plans SET plan_name = ?, duration_days = ?, price = ?, description = ? WHERE id = ?')
                    ->execute([...$values, $id]);
            }
            set_flash('success', 'Plan saved.');
            redirect('plans.php');
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '23000') {
                throw $ex;
            }
            $errors[] = 'A plan with that name already exists.';
        }
    }
}

$pageTitle = $id === null ? 'Add Plan' : 'Edit Plan';
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('plans.php')) ?>">Membership Plans</a></li>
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
            <label for="plan_name" class="form-label">Plan name</label>
            <input type="text" class="form-control" id="plan_name" name="plan_name" value="<?= e($plan['plan_name']) ?>"
                   minlength="2" maxlength="100" placeholder="e.g. Monthly Basic" required>
            <div class="invalid-feedback">Please enter a plan name.</div>
        </div>
        <div class="row g-3 mb-3">
            <div class="col-sm-6">
                <label for="duration_days" class="form-label">Duration (days)</label>
                <input type="number" class="form-control" id="duration_days" name="duration_days" list="duration_presets"
                       value="<?= e($plan['duration_days']) ?>" min="1" max="3650" step="1" required>
                <datalist id="duration_presets">
                    <option value="30">1 month</option>
                    <option value="90">3 months</option>
                    <option value="180">6 months</option>
                    <option value="365">1 year</option>
                </datalist>
                <div class="form-text">30 = 1 month, 90 = 3 months, 180 = 6 months, 365 = 1 year.</div>
                <div class="invalid-feedback">1 to 3650 days.</div>
            </div>
            <div class="col-sm-6">
                <label for="price" class="form-label">Price</label>
                <div class="input-group has-validation">
                    <span class="input-group-text">RM</span>
                    <input type="number" class="form-control" id="price" name="price" value="<?= e($plan['price']) ?>"
                           min="0" max="9999999.99" step="0.01" placeholder="0.00" required>
                    <div class="invalid-feedback">Please enter a price.</div>
                </div>
            </div>
        </div>
        <div class="mb-1">
            <label for="description" class="form-label">Description <span class="text-muted small">(optional)</span></label>
            <textarea class="form-control" id="description" name="description" rows="3" maxlength="1000"
                      placeholder="What's included, e.g. gym floor access, 2 classes per week"><?= e($plan['description'] ?? '') ?></textarea>
        </div>
        <?php if ($id !== null): ?>
            <div class="form-text">Changing the duration only affects future assignments and renewals, not current members' dates.</div>
        <?php endif; ?>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Save Plan</button>
        <a href="<?= e(url('plans.php')) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
