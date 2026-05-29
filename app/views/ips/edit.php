<?php
use App\View;
use App\Session;
/** @var int $ip */
/** @var string $ip_string */
/** @var array<string,mixed> $subnet */
/** @var string $subnet_cidr */
/** @var string $back_url */
/** @var array<string,mixed>|null $existing */
/** @var array<string,string> $input */
/** @var array<string,string> $errors */
$err = static fn(string $k): string => isset($errors[$k]) ? View::e($errors[$k]) : '';
$subnetId = (int) $subnet['id'];
?>
<h1>Edit <span class="mono"><?= View::e($ip_string) ?></span></h1>
<p class="muted">
    Enclosing subnet:
    <a href="/subnets/<?= $subnetId ?>" class="mono"><?= View::e($subnet_cidr) ?></a>
    · <a href="<?= View::e($back_url) ?>">&larr; back to IP list</a>
</p>

<?php if ($existing === null): ?>
    <p class="muted small">No per-IP record exists yet. Saving will create one.</p>
<?php endif; ?>

<form method="post" action="/ips/<?= View::e($ip_string) ?>" class="card" style="max-width:640px;">
    <input type="hidden" name="csrf" value="<?= View::e(Session::csrfToken()) ?>">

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
        <label>Assignment (customer / service / server)</label>
        <input type="text" name="assignment" maxlength="255"
               value="<?= View::e($input['assignment']) ?>">
        <?php if ($err('assignment')): ?><span style="color:var(--danger);"><?= $err('assignment') ?></span><?php endif; ?>
    </div>

    <div class="field">
        <label>Notes</label>
        <textarea name="notes" rows="4"><?= View::e($input['notes']) ?></textarea>
        <?php if ($err('notes')): ?><span style="color:var(--danger);"><?= $err('notes') ?></span><?php endif; ?>
    </div>

    <div class="row-actions">
        <button type="submit" class="primary">Save</button>
        <?php if ($existing !== null): ?>
            <button type="submit" formaction="/ips/<?= View::e($ip_string) ?>/delete"
                    formnovalidate
                    class="danger"
                    data-confirm="Reset <?= View::e($ip_string) ?> to default (status=available, no assignment, no notes)?">
                Reset to default
            </button>
        <?php endif; ?>
        <a href="<?= View::e($back_url) ?>" class="btn">Cancel</a>
    </div>
</form>
