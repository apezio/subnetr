<?php
use App\View;
use App\IpMath;
use App\IpMath6;
/** @var array<string,mixed> $params */
/** @var array<string,mixed> $result */

$rows        = $result['rows'];
$page        = (int) $result['page'];
$totalPages  = (int) $result['total_pages'];
$total       = (int) $result['total'];
$perPage     = (int) $result['per_page'];
$sort        = (string) $result['sort'];
$highlight   = array_flip(array_map('intval', $result['highlight_ids']));
$joinable    = $result['joinable_ids'] ?? [];
$showingFrom = $total === 0 ? 0 : (($page - 1) * $perPage + 1);
$showingTo   = min($page * $perPage, $total);
$countTxt    = $total === 0
    ? 'no rows'
    : number_format($showingFrom) . '–' . number_format($showingTo) . ' of ' . number_format($total);

// Build URL with current filters, swapping out specific keys.
$baseQuery = [
    'q'      => (string) $params['q'],
    'size'   => (string) $params['size'],
    'status' => (string) $params['status'],
    'sort'   => $sort,
    'page'   => (string) $page,
];
$urlWith = static function (array $override) use ($baseQuery): string {
    $q = array_filter(array_replace($baseQuery, $override), static fn($v) => $v !== '' && $v !== null);
    return '/subnets/_table?' . http_build_query($q);
};
// Current filters as a query string, appended to inline join POSTs so the
// refreshed table comes back filtered/sorted exactly like the current view.
$filterQs = http_build_query(array_filter($baseQuery, static fn($v) => $v !== '' && $v !== null));

$sortHeader = static function (string $key, string $label) use ($sort, $urlWith): string {
    $isActive = ($sort === $key) || ($sort === '-' . $key);
    $nextSort = $sort === $key ? '-' . $key : $key;
    $marker = !$isActive ? '' : ($sort === $key ? ' ▲' : ' ▼');
    $url = $urlWith(['sort' => $nextSort, 'page' => '1']);
    return '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '"
              hx-get="' . htmlspecialchars($url, ENT_QUOTES) . '"
              hx-target="#results" hx-push-url="true"
              class="' . ($isActive ? 'active' : 'muted') . '">'
         . htmlspecialchars($label, ENT_QUOTES) . $marker . '</a>';
};
?>
<?php if ($params['status'] === 'mergeable'): ?>
    <p class="muted small">Showing joinable pairs where <strong>both</strong> halves are <code>free</code> — ready to merge.</p>
<?php endif; ?>

<?php if ($params['q_desc'] !== ''): ?>
    <p class="muted small">Subnet matches <code><?= View::e($params['q_subnet']) ?></code>
       and description contains <code><?= View::e($params['q_desc']) ?></code>.</p>
<?php elseif ($params['q_kind'] === 'ip'): ?>
    <p class="muted small">Interpreted as IP lookup → highlighting longest-prefix match for
       <code><?= View::e($params['q']) ?></code>.</p>
<?php elseif ($params['q_kind'] === 'cidr'): ?>
    <p class="muted small">Interpreted as CIDR → showing subnets overlapping
       <code><?= View::e($params['q_cidr_label']) ?></code>.</p>
<?php endif; ?>

<?php if ($params['prefix'] !== null):
    $pfx = (int)$params['prefix'];
    $sizeTxt = [
        'eq' => 'exactly /' . $pfx,
        'lt' => 'larger than /' . $pfx,
        'le' => '/' . $pfx . ' and larger',
        'gt' => 'smaller than /' . $pfx,
        'ge' => '/' . $pfx . ' and smaller',
    ][$params['prefix_op']] ?? ('/' . $pfx);
?>
    <p class="muted small"><span class="result-count"><?= View::e($countTxt) ?></span>Size filter → <code><?= View::e($sizeTxt) ?></code>.</p>
<?php endif; ?>

<table class="rowselect" id="subnets-table">
<thead>
    <tr>
        <th class="ck"><input type="checkbox" id="ck-all" class="js-ck-all"></th>
        <th><?= $sortHeader('cidr', 'CIDR') ?></th>
        <th><?= $sortHeader('size', 'Size') ?></th>
        <th>Netmask</th>
        <th><?= $sortHeader('description', 'Description') ?></th>
        <th><?= $sortHeader('status', 'Status') ?></th>
        <th><?= $sortHeader('modified', 'Modified') ?></th>
        <th>Actions</th>
    </tr>
</thead>
<tbody id="subnets-tbody">
<?php if (!$rows): ?>
    <tr><td colspan="8" class="muted" style="text-align:center; padding:1.25rem;">
        No matching subnets.
    </td></tr>
<?php else: foreach ($result['buckets'] as $bucket):
    $bs   = $bucket['by_status'];
    $stat = [];
    if ($bs['assigned']  > 0) $stat[] = $bs['assigned'] . ' assigned';
    if ($bs['available'] > 0) $stat[] = $bs['available'] . ' free';
    if ($bs['reserved']  > 0) $stat[] = $bs['reserved']  . ' reserved';
    $isSingleton = !empty($bucket['singleton']);
    $ipTotal    = (int) $bucket['ip_total'];
    $ipAssigned = (int) $bucket['ip_assigned'];
    $bktPct     = $ipTotal > 0 ? (int) round($ipAssigned / $ipTotal * 100) : 0;
?>
    <?php if (!$isSingleton): ?>
    <tr class="bucket-header" data-bucket="<?= View::e($bucket['slug']) ?>">
        <td class="ck">
            <input type="checkbox" class="bucket-ck"
                   data-bucket="<?= View::e($bucket['slug']) ?>"
                   title="select all in this /<?= (int)$bucket['prefix'] ?>">
        </td>
        <td colspan="7">
            <button type="button" class="bucket-toggle"
                    data-bucket="<?= View::e($bucket['slug']) ?>"
                    aria-expanded="true">▼</button>
            <code class="bucket-cidr"><?= View::e($bucket['cidr']) ?></code>
            <span class="muted small">
                · <?= (int)$bucket['count'] ?> subnet<?= $bucket['count'] === 1 ? '' : 's' ?>
                <?= $stat ? '· ' . View::e(implode(' · ', $stat)) : '' ?>
            </span>
            <span class="bucket-usage" title="<?= number_format($ipAssigned) ?> of <?= number_format($ipTotal) ?> addresses assigned">
                <span class="bucket-donut" style="--pct:<?= $bktPct ?>"></span>
                <span class="bucket-pct"><?= $bktPct ?>%</span>
            </span>
        </td>
    </tr>
    <?php endif; ?>
    <?php foreach ($bucket['rows'] as $s):
        $id   = (int) $s['id'];
        $isV6 = (string)$s['family'] === 'v6';
        if ($isV6) {
            // v6 has no broadcast/netmask and an astronomical host count, so show the
            // /prefix and a 2^N address-count label instead of a dotted netmask/integer.
            $cidr = IpMath6::formatCidr((string)$s['start_v6'], (int)$s['prefix']);
            $blockSize = 0;
            $size = IpMath6::addressCountLabel((int)$s['prefix']);
            $netmask = '/' . (int)$s['prefix'];
        } else {
            $cidr = IpMath::formatCidr((int)$s['start_addr'], (int)$s['prefix']);
            $blockSize = IpMath::blockSize((int)$s['prefix']);
            $size = number_format($blockSize);
            $netmask = IpMath::intToIp(IpMath::netmask((int)$s['prefix']));
        }
        $maxPrefix = $isV6 ? 128 : 32;
        $isUsed = (string)$s['status'] !== 'available';
        $isHi = isset($highlight[$id]);
        $cls  = ($isSingleton ? 'bucket-solo' : 'bucket-child') . ($isHi ? ' highlight' : '');
        $joinUrl = isset($joinable[$id])
            ? '/subnets/' . $id . '/join' . ($filterQs !== '' ? '?' . $filterQs : '')
            : null;
        $joinWarn = isset($joinable[$id])
            ? ($cidr . ' and ' . $joinable[$id]['partner_cidr'] . ' are not both marked “free”. '
               . 'Merge them into ' . $joinable[$id]['parent_cidr'] . ' anyway?')
            : '';
    ?>
    <tr class="<?= $cls ?>" data-id="<?= $id ?>" data-size="<?= $blockSize ?>" data-used="<?= $isUsed ? '1' : '0' ?>"<?= $isSingleton ? '' : ' data-parent="' . View::e($bucket['slug']) . '"' ?>>
        <td class="ck"><input type="checkbox" name="ids[]" value="<?= $id ?>"></td>
        <td class="mono indent seltext"><span class="cidr-cell"><a href="/subnets/<?= $id ?>" draggable="false"><?= View::e($cidr) ?></a><?php if (isset($joinable[$id])): $j = $joinable[$id]; $arrow = $j['is_lower'] ? '▾' : '▴'; $dir = $j['is_lower'] ? 'down' : 'up'; ?><a href="/subnets/<?= $id ?>/join" hx-post="<?= View::e($joinUrl) ?>" hx-target="#results" hx-swap="innerHTML" class="join-flag join-trigger <?= $dir ?><?= $j['both_free'] ? ' free' : '' ?>" data-partner="<?= (int)$j['partner_id'] ?>" data-both-free="<?= $j['both_free'] ? '1' : '0' ?>" data-warn="<?= View::e($joinWarn) ?>" title="Join with <?= View::e($j['partner_cidr']) ?> → <?= View::e($j['parent_cidr']) ?>"><?= $arrow ?></a><?php endif; ?></span></td>
        <td class="mono muted"><?= $size ?></td>
        <td class="mono muted"><?= View::e($netmask) ?></td>
        <td class="seltext desc-edit" data-id="<?= $id ?>" data-desc="<?= View::e((string) $s['description']) ?>" title="Double-click to edit"><?= View::e((string) $s['description']) ?></td>
        <td><span class="status-<?= View::e((string)$s['status']) ?>"><?= View::e((string)$s['status']) ?></span></td>
        <td class="muted mono"><?= View::e(substr((string) $s['modified_at'], 0, 10)) ?></td>
        <td class="small row-acts"><?php
            $acts = [];
            if ((int)$s['prefix'] < $maxPrefix) {
                $acts[] = '<a href="/subnets/' . $id . '/split">Split</a>';
            }
            echo implode(' · ', $acts);
        ?></td>
    </tr>
    <?php endforeach; ?>
<?php endforeach; endif; ?>
</tbody>
<?php if ($rows): ?>
<tfoot>
    <tr class="select-all-foot">
        <td class="ck"><input type="checkbox" class="js-ck-all" id="ck-all-bottom" title="select all on this page"></td>
        <td colspan="7"><label for="ck-all-bottom" class="muted small">Select all on this page</label></td>
    </tr>
</tfoot>
<?php endif; ?>
</table>

<div class="pager">
    <span class="muted small"><?= View::e($countTxt) ?></span>
    <?php if ($totalPages > 1):
        $prev = max(1, $page - 1);
        $next = min($totalPages, $page + 1);
        $hxAttr = fn(string $url) => 'hx-get="' . htmlspecialchars($url, ENT_QUOTES) . '" hx-target="#results" hx-push-url="true"';
    ?>
        <span class="pages">
            <a href="<?= View::e($urlWith(['page' => '1'])) ?>"      <?= $hxAttr($urlWith(['page' => '1'])) ?>>« first</a>
            <a href="<?= View::e($urlWith(['page' => (string)$prev])) ?>" <?= $hxAttr($urlWith(['page' => (string)$prev])) ?>>‹ prev</a>
            <span class="muted small">page <?= $page ?> / <?= $totalPages ?></span>
            <a href="<?= View::e($urlWith(['page' => (string)$next])) ?>" <?= $hxAttr($urlWith(['page' => (string)$next])) ?>>next ›</a>
            <a href="<?= View::e($urlWith(['page' => (string)$totalPages])) ?>" <?= $hxAttr($urlWith(['page' => (string)$totalPages])) ?>>last »</a>
        </span>
    <?php endif; ?>
</div>
