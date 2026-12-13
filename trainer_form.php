<?php
/**
 * Staff page: add a trainer (trainer_form.php) or edit one (trainer_form.php?id=3). FR_5.1
 * Status is changed with Deactivate / Re-activate on trainer_view.php, not here.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';

$admin = require_login();

const TRAINER_SPECIALISATIONS = ['Yoga', 'Pilates', 'HIIT', 'Strength', 'Cardio', 'Boxing', 'Zumba', 'Spin'];

$id      = isset($_GET['id']) ? (int) $_GET['id'] : null;
$trainer = ['full_name' => '', 'email' => '', 'phone' => '', 'specialization' => '', 'bio' => '', 'photo' => null];
$errors  = [];

if ($id !== null) {
    $stmt = db()->prepare('SELECT * FROM trainers WHERE id = ?');
    $stmt->execute([$id]);
    $trainer = $stmt->fetch();
    if (!$trainer) {
        set_flash('danger', 'Trainer not found.');
        redirect('trainers.php');
    }
}

if (is_post()) {
    $input = member_input(['full_name', 'email', 'phone', 'specialization', 'bio']);   // trims, normalises phone
    $trainer = array_merge($trainer, $input);
    $photo   = uploaded_photo();
    $oldPhoto = $trainer['photo'];

    if (!verify_csrf()) {
        $errors[] = 'Your form expired. Please try again.';
    }
    // Name, email, phone format + duplicates among trainers.
    $errors = [...$errors, ...validate_member(
        ['full_name' => $input['full_name'], 'email' => $input['email'], 'phone' => $input['phone']], $id, 'trainers'
    )];
    if (mb_strlen($input['specialization']) > 100) {
        $errors[] = 'Specialisation must be 100 characters or less.';
    }
    if (mb_strlen($input['bio']) > 2000) {
        $errors[] = 'Bio must be 2000 characters or less.';
    }
    if ($photo && ($photoError = trainer_photo_error($photo))) {
        $errors[] = $photoError;
    }

    if (!$errors) {
        // New upload replaces the old photo; "Remove photo" clears it; otherwise keep it.
        $newPhoto = $photo ? store_trainer_photo($photo) : (post_string('remove_photo') === '1' ? null : $oldPhoto);
        $values   = [$input['full_name'], $input['email'], $input['phone'],
                     $input['specialization'] ?: null, $input['bio'] ?: null, $newPhoto];
        try {
            if ($id === null) {
                db()->prepare('INSERT INTO trainers (full_name, email, phone, specialization, bio, photo) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute($values);
                $id = (int) db()->lastInsertId();
            } else {
                db()->prepare('UPDATE trainers SET full_name = ?, email = ?, phone = ?, specialization = ?, bio = ?, photo = ? WHERE id = ?')
                    ->execute([...$values, $id]);
            }
            if ($oldPhoto !== $newPhoto) {
                delete_trainer_photo($oldPhoto);       // replaced or removed - don't leave the old file behind
            }
            set_flash('success', 'Trainer saved.');
            redirect('trainer_view.php?id=' . $id);
        } catch (PDOException $ex) {
            if ($newPhoto !== $oldPhoto) {
                delete_trainer_photo($newPhoto);       // not saved, so the new file isn't needed
            }
            if ($ex->getCode() !== '23000') {
                throw $ex;
            }
            $errors[] = 'That email or phone number is already used by another trainer.';   // saved by someone a moment ago
        }
    }
}

$pageTitle = $id === null ? 'Add Trainer' : 'Edit Trainer';
require __DIR__ . '/includes/header.php';
?>
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?= e(url('trainers.php')) ?>">Trainers</a></li>
        <?php if ($id !== null): ?>
            <li class="breadcrumb-item"><a href="<?= e(url('trainer_view.php?id=' . $id)) ?>"><?= e($trainer['full_name']) ?></a></li>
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

<form method="post" enctype="multipart/form-data" class="needs-validation card border-0 shadow-sm" style="max-width: 720px" novalidate>
    <div class="card-body">
        <?= csrf_field() ?>
        <div class="d-flex align-items-center gap-3 mb-3">
            <?= trainer_avatar($trainer, 80) ?>
            <div class="flex-grow-1">
                <label for="photo" class="form-label">Photo <span class="text-muted small">(optional)</span></label>
                <input type="file" class="form-control" id="photo" name="photo"
                       accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">
                <div class="form-text">JPG, PNG or WebP, up to 2 MB. Square photos look best.
                    <?php if ($errors): ?><strong>Please choose the photo again.</strong><?php endif; ?></div>
                <?php if ($trainer['photo']): ?>
                    <div class="form-check mt-1">
                        <input class="form-check-input" type="checkbox" id="remove_photo" name="remove_photo" value="1">
                        <label class="form-check-label" for="remove_photo">Remove current photo</label>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="mb-3"><?= member_field('full_name', $trainer) ?></div>
        <div class="row g-3 mb-3">
            <div class="col-sm-6"><?= member_field('email', $trainer) ?></div>
            <div class="col-sm-6"><?= member_field('phone', $trainer) ?></div>
        </div>
        <div class="mb-3">
            <label for="specialization" class="form-label">Specialisation <span class="text-muted small">(optional)</span></label>
            <input type="text" class="form-control" id="specialization" name="specialization" list="specialisations"
                   value="<?= e($trainer['specialization'] ?? '') ?>" maxlength="100" placeholder="e.g. Yoga, HIIT">
            <datalist id="specialisations">
                <?php foreach (TRAINER_SPECIALISATIONS as $s): ?><option value="<?= e($s) ?>"><?php endforeach; ?>
            </datalist>
        </div>
        <div class="mb-1">
            <label for="bio" class="form-label">Bio <span class="text-muted small">(optional)</span></label>
            <textarea class="form-control" id="bio" name="bio" rows="3" maxlength="2000"
                      placeholder="Certifications, experience..."><?= e($trainer['bio'] ?? '') ?></textarea>
        </div>
    </div>
    <div class="card-footer bg-white d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>Save Trainer</button>
        <a href="<?= e(url($id === null ? 'trainers.php' : 'trainer_view.php?id=' . $id)) ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>
<?php require __DIR__ . '/includes/footer.php'; ?>
