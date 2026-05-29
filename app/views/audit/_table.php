<?php
use App\View;
/** @var array<string,mixed> $params */
/** @var array<string,mixed> $result */

$rows       = $result['rows'];
$page       = (int) $result['page'];
$totalPages = (int) $result['total_pages'];
$total      = (int) $result['total'];
$perPage    = (int) $result['per_page'];
$showingFrom = $total === 0 ? 0 : (($page - 1) * $perPage + 1);
$showingTo   = min($page * $perPage, $total);

$baseQuery = [
    'admin_id'    => $params['admin_id'] !== null ? (string)$params['admin_id'] : '',
    'entity_type' => (string)$params['entity_type'],
    'action_like' => (string)$params['action_like'],
    'from'        => (string)$params['from'],
    'to'          => (string)$params['to'],
    'page'        => (string)$page,
];
$urlWith = static function (array $override) use ($baseQuery): string {
    $q = array_filter(array_replace($baseQuery, $override), static fn ($v) => $v !== '' && $v !== null);
    return '/audit/_table?' . http_build_query($q);
};
$prettyJson = static function (?string $s): string {
    if ($s === null || $s === '') return '';
    $d = json_decode($s, true);
    if ($d === null) return $s;
    return (string) json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
};
?>
<p class="muted small">
    <?php if ($total === 0): ?>
        no audit rows match your filters
    <?php else: ?>
        <?= number_format($showingFrom) ?>–<?= number_format($showingTo) ?> of <?= number_format($total) ?>
    <?php endif; ?>
</p>

<table>
    <thead>
        <tr>
            <th>When (UTC)</th>
            <th>Admin</th>
            <th>Action</th>
            <th>Entity</th>
            <th>Ref</th>
            <th>Summary</th>
        </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="6" class="muted" style="text-align:center; padding:1.25rem;">no rows</td></tr>
    <?php else: foreach ($rows as $r):
        $before = $prettyJson($r['before_json'] ?? null);
        $after  = $prettyJson($r['after_json']  ?? null);
        $hasBlob = $before !== '' || $after !== '';
    ?>
        <tr class="audit-entry<?= $hasBlob ? ' has-diff' : '' ?>">
            <td class="muted mono small"><?= View::e((string)$r['ts']) ?></td>
            <td><?= View::e((string)($r['admin_username'] ?? '—')) ?></td>
            <td class="mono small"><?= View::e((string)$r['action']) ?></td>
            <td class="muted small"><?= View::e((string)$r['entity_type']) ?></td>
            <td class="mono small"><?= View::e((string)$r['entity_ref']) ?></td>
            <td><?= View::e((string)$r['summary']) ?></td>
        </tr>
        <?php if ($hasBlob): ?>
        <tr class="audit-diff">
            <td colspan="6">
                <details class="audit-diff-box">
                    <summary class="muted small">before / after</summary>
                    <div class="audit-diff-grid">
                        <div>
                            <p class="muted small" style="margin: 0 0 0.25rem;">before</p>
                            <pre class="mono small"><?= View::e($before) ?: '—' ?></pre>
                        </div>
                        <div>
                            <p class="muted small" style="margin: 0 0 0.25rem;">after</p>
                            <pre class="mono small"><?= View::e($after) ?: '—' ?></pre>
                        </div>
                    </div>
                </details>
            </td>
        </tr>
        <?php endif; ?>
    <?php endforeach; endif; ?>
    </tbody>
</table>

<?php if ($totalPages > 1):
    $prev = max(1, $page - 1);
    $next = min($totalPages, $page + 1);
    $hxAttr = static fn (string $url) => 'hx-get="' . htmlspecialchars($url, ENT_QUOTES) . '" hx-target="#audit-results" hx-push-url="true"';
?>
<div class="pager">
    <span class="pages">
        <a href="<?= View::e($urlWith(['page' => '1'])) ?>"               <?= $hxAttr($urlWith(['page' => '1'])) ?>>« first</a>
        <a href="<?= View::e($urlWith(['page' => (string)$prev])) ?>"     <?= $hxAttr($urlWith(['page' => (string)$prev])) ?>>‹ prev</a>
        <span class="muted small">page <?= $page ?> / <?= $totalPages ?></span>
        <a href="<?= View::e($urlWith(['page' => (string)$next])) ?>"     <?= $hxAttr($urlWith(['page' => (string)$next])) ?>>next ›</a>
        <a href="<?= View::e($urlWith(['page' => (string)$totalPages])) ?>"<?= $hxAttr($urlWith(['page' => (string)$totalPages])) ?>>last »</a>
    </span>
</div>
<?php endif; ?>
