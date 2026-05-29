<?php
use App\View;
use App\Session;
/** @var array<string,mixed> $subnet */
/** @var string $parent_cidr */
/** @var int $parent_prefix */
/** @var int $target_prefix */
/** @var array<string,mixed> $preview */
/** @var array<string,mixed>|null $blocker */
/** @var int $max_prefix */
/** @var array<string,string> $errors */
$id = (int) $subnet['id'];
$maxPrefix = (int) ($max_prefix ?? 32);
?>
<h1>Split <span class="mono"><?= View::e($parent_cidr) ?></span></h1>
<p class="muted"><a href="/subnets/<?= $id ?>">&larr; back to subnet</a></p>

<?php if (isset($errors['_nested'])): ?>
    <div class="flash error"><?= View::e($errors['_nested']) ?></div>
<?php elseif ($blocker !== null):
    $blockerCidr = (string)($blocker['family'] ?? 'v4') === 'v6'
        ? \App\IpMath6::formatCidr((string)$blocker['start_v6'], (int)$blocker['prefix'])
        : \App\IpMath::formatCidr((int)$blocker['start_addr'], (int)$blocker['prefix']);
?>
    <div class="flash error">
        Cannot split: nested subnet
        <span class="mono"><?= View::e($blockerCidr) ?></span>
        (id #<?= (int)$blocker['id'] ?>) sits inside this block. Remove or join it first.
    </div>
<?php endif; ?>

<form method="post" action="/subnets/<?= $id ?>/split" class="card" style="max-width:640px;">
    <input type="hidden" name="csrf" value="<?= View::e(Session::csrfToken()) ?>">

    <div class="field">
        <label>Target child prefix</label>
        <select name="target_prefix"
                hx-get="/subnets/<?= $id ?>/split/_preview"
                hx-trigger="change"
                hx-target="#split-preview"
                hx-include="this">
            <?php for ($p = $parent_prefix + 1; $p <= $maxPrefix; $p++):
                $count = 1 << ($p - $parent_prefix);
            ?>
                <option value="<?= $p ?>" <?= $p === $target_prefix ? 'selected' : '' ?>>
                    /<?= $p ?> — <?= $count ?> child<?= $count === 1 ? '' : 'ren' ?>
                </option>
            <?php endfor; ?>
        </select>
        <?php if (isset($errors['target_prefix'])): ?>
            <span style="color:var(--danger);"><?= View::e($errors['target_prefix']) ?></span>
        <?php endif; ?>
    </div>

    <div id="split-preview">
        <?php View::fragment('subnets/_split_preview', [
            'subnet' => $subnet, 'parent_cidr' => $parent_cidr,
            'target_prefix' => $target_prefix, 'preview' => $preview,
        ]); ?>
    </div>

    <div class="row-actions" style="margin-top:1rem;">
        <button type="submit" class="primary"
                <?= $blocker !== null ? 'disabled' : '' ?>
                data-confirm="Split <?= View::e($parent_cidr) ?> into <?= (int)$preview['count'] ?> × /<?= (int)$target_prefix ?>? This deletes the parent.">
            Split
        </button>
        <a href="/subnets/<?= $id ?>" class="btn">Cancel</a>
    </div>
</form>
