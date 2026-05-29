<?php
use App\View;
use App\IpMath;
use App\IpMath6;
use App\Session;
/** @var array<string,mixed> $subnet */
/** @var array<string,mixed> $info */
$id = (int) $subnet['id'];
$selfCidr = (string) $subnet['family'] === 'v6'
    ? IpMath6::formatCidr((string)$subnet['start_v6'], (int)$subnet['prefix'])
    : IpMath::formatCidr((int)$subnet['start_addr'], (int)$subnet['prefix']);
?>
<h1>Join <span class="mono"><?= View::e($selfCidr) ?></span></h1>
<p class="muted"><a href="/subnets/<?= $id ?>">&larr; back to subnet</a></p>

<?php if (!$info['can_join']): ?>
    <div class="flash error"><?= View::e((string)$info['reason']) ?></div>
    <p class="muted small">
        <?php if ($info['sibling_cidr']): ?>
            Sibling block would be <span class="mono"><?= View::e($info['sibling_cidr']) ?></span>;
            resulting parent would be <span class="mono"><?= View::e((string)$info['parent_cidr']) ?></span>.
        <?php endif; ?>
    </p>
<?php else:
    $sib = $info['sibling_row'];
    $sibCidr = $info['sibling_cidr'];
    $parentCidr = $info['parent_cidr'];
?>
    <div class="card" style="max-width:760px;">
        <p class="muted small" style="margin-top:0;">Joining two aligned /<?= (int)$subnet['prefix'] ?>s into one /<?= (int)$info['parent_prefix'] ?>.</p>

        <div class="two-col" style="gap: 0.75rem;">
            <div class="card" style="background: var(--bg);">
                <h2 style="margin:0 0 0.5rem; font-size: 0.9rem;">A</h2>
                <p class="mono"><?= View::e($selfCidr) ?></p>
                <p class="muted small"><?= View::e((string)$subnet['description']) ?: '—' ?> · <?= View::e((string)$subnet['status']) ?></p>
            </div>
            <div class="card" style="background: var(--bg);">
                <h2 style="margin:0 0 0.5rem; font-size: 0.9rem;">B (sibling)</h2>
                <p class="mono"><?= View::e($sibCidr) ?></p>
                <p class="muted small"><?= View::e((string)$sib['description']) ?: '—' ?> · <?= View::e((string)$sib['status']) ?></p>
            </div>
        </div>

        <p style="margin: 1rem 0 0.25rem;">
            → Resulting parent: <span class="mono"><?= View::e($parentCidr) ?></span>
        </p>
        <p class="muted small">
            Parent status will be <code>available</code>; assignment cleared.
            Description merges if A and B agree, otherwise becomes
            <code>merged: A / B</code> (truncated to 100 chars). Notes from both are concatenated.
            Per-IP overrides survive — they're not tied to subnet rows.
        </p>

        <form method="post" action="/subnets/<?= $id ?>/join" style="margin-top: 1rem;">
            <input type="hidden" name="csrf" value="<?= View::e(Session::csrfToken()) ?>">
            <button type="submit" class="primary"
                    data-confirm="Merge <?= View::e($selfCidr) ?> + <?= View::e($sibCidr) ?> into <?= View::e($parentCidr) ?>? Both children will be deleted.">
                Confirm join
            </button>
            <a href="/subnets/<?= $id ?>" class="btn">Cancel</a>
        </form>
    </div>
<?php endif; ?>
