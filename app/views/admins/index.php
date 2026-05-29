<?php
use App\View;
use App\Session;
use App\Auth;
/** @var list<array<string,mixed>> $admins */
/** @var array{kind:string,msg:string}|null $flash */
$me = Auth::current();
$csrf = Session::csrfToken();
?>
<h1>Admins</h1>

<?php if ($flash): ?>
    <div class="flash <?= View::e($flash['kind']) ?>"><?= View::e($flash['msg']) ?></div>
<?php endif; ?>

<div class="admins-layout">
<div class="admins-table">
<table>
    <thead>
        <tr>
            <th>Username</th>
            <th>Display name</th>
            <th>Status</th>
            <th>Created</th>
            <th>Last login</th>
            <th>Actions</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($admins as $a): ?>
        <tr>
            <td class="mono"><?= View::e($a['username']) ?><?php if ((int)$a['id'] === (int)$me['id']): ?> <span class="muted">(you)</span><?php endif; ?></td>
            <td><?= View::e($a['display_name']) ?></td>
            <td>
                <?php if ((int)$a['is_active'] === 1): ?>
                    <span class="status-available">active</span>
                <?php else: ?>
                    <span class="muted">disabled</span>
                <?php endif; ?>
            </td>
            <td class="muted mono"><?= View::e($a['created_at']) ?></td>
            <td class="muted mono"><?= View::e($a['last_login_at'] ?? '—') ?></td>
            <td class="row-actions">
                <details>
                    <summary>Edit</summary>
                    <form method="post" action="/admins/<?= (int)$a['id'] ?>" style="margin-top:.5rem;">
                        <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                        <div class="field">
                            <label>Display name</label>
                            <input type="text" name="display_name" value="<?= View::e($a['display_name']) ?>" required maxlength="100">
                        </div>
                        <div class="field">
                            <label>New password (blank to keep)</label>
                            <input type="password" name="password" minlength="12">
                        </div>
                        <button type="submit" class="primary">Save</button>
                    </form>
                </details>
                <?php if ((int)$a['id'] !== (int)$me['id']): ?>
                    <form method="post" action="/admins/<?= (int)$a['id'] ?>/disable"
                          data-confirm="<?= (int)$a['is_active'] === 1 ? 'Disable' : 'Enable' ?> <?= View::e($a['username']) ?>?">
                        <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
                        <button type="submit"><?= (int)$a['is_active'] === 1 ? 'Disable' : 'Enable' ?></button>
                    </form>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>

<aside class="admins-add">
<h2>Add an admin</h2>
<form method="post" action="/admins" class="card">
    <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
    <div class="field">
        <label>Username (lowercase, dots/dashes/underscores allowed)</label>
        <input type="text" name="username" required pattern="[a-z0-9._-]{1,64}" maxlength="64">
    </div>
    <div class="field">
        <label>Display name</label>
        <input type="text" name="display_name" required maxlength="100">
    </div>
    <div class="field">
        <label>Password (≥ 12 chars)</label>
        <input type="password" name="password" required minlength="12">
    </div>
    <button type="submit" class="primary">Create admin</button>
</form>
</aside>
</div>
