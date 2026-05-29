<?php
use App\View;
use App\Session;
/** @var array<string,string> $input */
/** @var array<string,string> $errors */
/** @var string $action  POST target URL */
/** @var string $submit  Submit button label */
/** @var bool   $isEdit  whether to render hidden modified_at_seen */
$err = static fn(string $k): string => isset($errors[$k]) ? View::e($errors[$k]) : '';
?>
<form method="post" action="<?= View::e($action) ?>" class="card" style="max-width:640px;">
    <input type="hidden" name="csrf" value="<?= View::e(Session::csrfToken()) ?>">
    <?php if ($isEdit && !empty($input['modified_at_seen'])): ?>
        <input type="hidden" name="modified_at_seen" value="<?= View::e($input['modified_at_seen']) ?>">
    <?php endif; ?>

    <?php if (isset($errors['_conflict'])): ?>
        <div class="flash error"><?= View::e($errors['_conflict']) ?></div>
    <?php endif; ?>

    <div class="field">
        <label>CIDR</label>
        <input type="text" name="cidr" required maxlength="64"
               placeholder="10.0.0.0/24 or 2001:db8::/48"
               value="<?= View::e($input['cidr']) ?>"
               class="mono">
        <span class="muted small">IPv4 or IPv6, network-aligned (e.g. <code>10.0.0.0/24</code>, <code>2001:db8::/48</code>).</span>
        <?php if ($err('cidr')): ?><span class="muted" style="color:var(--danger);"><?= $err('cidr') ?></span><?php endif; ?>
    </div>

    <div class="field">
        <label>Description (≤ 100 chars)</label>
        <input type="text" name="description" maxlength="100"
               value="<?= View::e($input['description']) ?>">
        <?php if ($err('description')): ?><span style="color:var(--danger);"><?= $err('description') ?></span><?php endif; ?>
    </div>

    <div class="field">
        <label>Status</label>
        <select name="status">
            <?php foreach (['available','assigned','reserved'] as $s): ?>
                <option value="<?= $s ?>" <?= $input['status'] === $s ? 'selected' : '' ?>><?= $s ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($err('status')): ?><span style="color:var(--danger);"><?= $err('status') ?></span><?php endif; ?>
    </div>

    <div class="field">
        <label>Assignment (customer / service / server, freeform)</label>
        <input type="text" name="assignment" maxlength="255"
               value="<?= View::e($input['assignment']) ?>">
        <?php if ($err('assignment')): ?><span style="color:var(--danger);"><?= $err('assignment') ?></span><?php endif; ?>
    </div>

    <div class="field">
        <label>Notes</label>
        <textarea name="notes" rows="5"><?= View::e($input['notes']) ?></textarea>
        <?php if ($err('notes')): ?><span style="color:var(--danger);"><?= $err('notes') ?></span><?php endif; ?>
    </div>

    <button type="submit" class="primary"><?= View::e($submit) ?></button>
</form>
