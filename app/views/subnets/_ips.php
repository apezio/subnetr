<?php
use App\View;
use App\IpMath;
/** @var array<string,mixed> $subnet */
/** @var array<string,mixed> $ip_page */

$subnetId   = (int) $subnet['id'];
$page       = (int) $ip_page['page'];
$totalPages = (int) $ip_page['total_pages'];
$pageStart  = (int) $ip_page['page_start'];
$pageEnd    = (int) $ip_page['page_end'];
$start      = (int) $ip_page['start_addr'];
$end        = (int) $ip_page['end_addr'];
$total      = $end - $start + 1;
$rows       = $ip_page['rows'];
$ptrEnabled = (bool) ($ip_page['ptr_enabled'] ?? false);

$pageUrl = static fn(int $p): string => "/subnets/$subnetId/_ips?page=$p";
$shownFrom = number_format($pageStart - $start + 1);
$shownTo   = number_format($pageEnd   - $start + 1);
?>
<p class="muted small">
    Showing IPs #<?= $shownFrom ?>–<?= $shownTo ?> of <?= number_format($total) ?>
    (page <?= $page ?> / <?= $totalPages ?>)
    · <?= (int) $ip_page['override_count'] ?> overridden in this subnet
</p>

<table>
    <thead>
        <tr>
            <th>IP</th>
            <th>Status</th>
            <th>Assignment</th>
            <?php if ($ptrEnabled): ?><th>PTR</th><?php endif; ?>
            <th>Notes</th>
            <th>Modified</th>
            <th>By</th>
            <th></th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r):
        $noteStr = (string)$r['notes'];
        $noteTrunc = mb_strlen($noteStr) > 60 ? mb_substr($noteStr, 0, 57) . '…' : $noteStr;
    ?>
        <tr<?= !$r['is_override'] ? ' class="muted-row"' : '' ?>>
            <td class="mono"><?= View::e($r['ip_string']) ?></td>
            <td><span class="status-<?= View::e($r['status']) ?>"><?= View::e($r['status']) ?></span></td>
            <td><?= View::e($r['assignment']) ?></td>
            <?php if ($ptrEnabled): ?><td class="mono small"><?= View::e($r['ptr']) ?: '<span class="muted">—</span>' ?></td><?php endif; ?>
            <td><?= View::e($noteTrunc) ?></td>
            <td class="muted mono small"><?= View::e($r['modified_at']) ?: '—' ?></td>
            <td class="muted small"><?= View::e($r['modified_by_name']) ?: '—' ?></td>
            <td><a href="/ips/<?= View::e($r['ip_string']) ?>/edit" class="small">Edit</a></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php if ($totalPages > 1):
    $prev = max(1, $page - 1);
    $next = min($totalPages, $page + 1);
    $hxAttr = static fn(string $url) => 'hx-get="' . htmlspecialchars($url, ENT_QUOTES) . '" hx-target="#ip-results" hx-push-url="true"';
?>
<div class="pager">
    <span class="pages">
        <a href="<?= View::e($pageUrl(1)) ?>"           <?= $hxAttr($pageUrl(1)) ?>>« first</a>
        <a href="<?= View::e($pageUrl($prev)) ?>"       <?= $hxAttr($pageUrl($prev)) ?>>‹ prev</a>
        <span class="muted small">page <?= $page ?> / <?= $totalPages ?></span>
        <a href="<?= View::e($pageUrl($next)) ?>"       <?= $hxAttr($pageUrl($next)) ?>>next ›</a>
        <a href="<?= View::e($pageUrl($totalPages)) ?>" <?= $hxAttr($pageUrl($totalPages)) ?>>last »</a>
    </span>
</div>
<?php endif; ?>
