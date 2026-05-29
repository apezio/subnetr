<?php
use App\View;
/** @var array<string,mixed> $subnet */
/** @var string $parent_cidr */
/** @var int $target_prefix */
/** @var array{count:int,first_few:list<array{cidr:string,start:int,end:int}>,truncated:bool,total_addresses:int} $preview */
?>
<div class="card" style="margin-top:0.75rem;">
    <p class="muted small" style="margin:0 0 0.5rem;">
        <?= View::e($parent_cidr) ?> would be split into <strong><?= (int)$preview['count'] ?></strong> ×
        <span class="mono">/<?= (int)$target_prefix ?></span>
        (<?= View::e((string)($preview['addr_each'] ?? number_format((int)$preview['total_addresses']))) ?> addresses each).
        Children inherit the parent's description and notes; status resets to
        <code>available</code> and assignment is cleared.
    </p>
    <table>
        <thead><tr><th>#</th><th>CIDR</th></tr></thead>
        <tbody>
        <?php foreach ($preview['first_few'] as $i => $c): ?>
            <tr><td class="muted mono"><?= $i + 1 ?></td>
                <td class="mono"><?= View::e($c['cidr']) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($preview['truncated']): ?>
            <tr><td class="muted">…</td>
                <td class="muted">+ <?= (int)$preview['count'] - count($preview['first_few']) ?> more not shown</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
