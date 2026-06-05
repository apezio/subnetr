<?php
use App\View;
use App\Session;
/** @var array<string,mixed> $subnet */
/** @var array<string,mixed> $info */
/** @var array<string,mixed>|null $modifier */
/** @var array<string,mixed> $ip_page */
/** @var array{kind:string,msg:string}|null $flash */
$id = (int) $subnet['id'];
$csrf = Session::csrfToken();
$isV6 = (string) $subnet['family'] === 'v6';
$maxPrefix = $isV6 ? 128 : 32;
$prefix = (int) $subnet['prefix'];

// Assignable host range as integers, for the client-side "Copy usable IPs" button.
// Excludes the network address, the gateway (first host), and the broadcast.
// /31 (point-to-point) and /32 have no such reserved addresses — copy the whole block.
// v6 has no such concept and its blocks can't be enumerated, so the button is v4-only.
$canCopyIps = false;
if (!$isV6) {
    $startI = (int) $subnet['start_addr'];
    $endI   = (int) $subnet['end_addr'];
    $uFirst = $prefix >= 31 ? $startI : $startI + 2;
    $uLast  = $prefix >= 31 ? $endI   : $endI - 1;
    $uCount = max(0, $uLast - $uFirst + 1);
    $canCopyIps = $uCount > 0;
}
?>
<h1><span class="mono"><?= View::e($info['cidr']) ?></span></h1>
<p class="muted"><a href="/subnets">&larr; back to list</a></p>

<?php if ($flash): ?>
    <div class="flash <?= View::e($flash['kind']) ?>"><?= View::e($flash['msg']) ?></div>
<?php endif; ?>

<div class="two-col">

<section class="card">
    <h2 style="margin-top:0;">Metadata</h2>
    <table>
        <tr><th>Description</th><td class="desc-edit" data-id="<?= $id ?>" data-desc="<?= View::e((string)$subnet['description']) ?>" title="Double-click to edit"><?= View::e((string)$subnet['description']) ?: '<span class="muted">—</span>' ?></td></tr>
        <tr><th>Status</th><td><span class="status-<?= View::e((string)$subnet['status']) ?>"><?= View::e((string)$subnet['status']) ?></span></td></tr>
        <tr><th>Assignment</th><td><?= View::e((string)$subnet['assignment']) ?: '<span class="muted">—</span>' ?></td></tr>
        <tr><th>Notes</th><td><?= nl2br(View::e((string)($subnet['notes'] ?? ''))) ?: '<span class="muted">—</span>' ?></td></tr>
        <tr><th>Created</th><td class="muted mono"><?= View::e((string)$subnet['created_at']) ?></td></tr>
        <tr><th>Modified</th><td class="muted mono"><?= View::e((string)$subnet['modified_at']) ?></td></tr>
        <tr><th>Modified by</th><td>
            <?= $modifier ? View::e($modifier['display_name']) . ' <span class="muted mono">(' . View::e($modifier['username']) . ')</span>' : '<span class="muted">—</span>' ?>
        </td></tr>
    </table>
    <div class="row-actions" style="margin-top:1rem;">
        <a href="/subnets/<?= $id ?>/edit" class="btn">Edit</a>
        <?php if ($prefix < $maxPrefix): ?>
            <a href="/subnets/<?= $id ?>/split" class="btn">Split…</a>
        <?php endif; ?>
        <?php if ($prefix > 0): ?>
            <a href="/subnets/<?= $id ?>/join" class="btn">Join…</a>
        <?php endif; ?>
        <form method="post" action="/subnets/<?= $id ?>/delete"
              data-confirm="Delete <?= View::e($info['cidr']) ?><?= (int)$ip_page['override_count'] > 0 ? ' AND ' . (int)$ip_page['override_count'] . ' per-IP record(s)' : '' ?>?">
            <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
            <button type="submit" class="danger">Delete</button>
        </form>
    </div>
</section>

<section class="card">
    <h2 style="margin-top:0;">Network</h2>
    <table>
    <?php if ($isV6): ?>
        <tr><th>First address</th><td class="mono"><?= View::e($info['network']) ?></td></tr>
        <tr><th>Last address</th><td class="mono"><?= View::e($info['last']) ?></td></tr>
        <tr><th>Prefix</th><td class="mono">/<?= $prefix ?></td></tr>
        <tr><th>Total addresses</th><td class="mono"><?= View::e($info['count']) ?></td></tr>
        <tr><th>Per-IP overrides</th><td class="mono"><?= number_format((int)$ip_page['override_count']) ?></td></tr>
    <?php else: ?>
        <tr><th>Network</th><td class="mono"><?= View::e($info['network']) ?></td></tr>
        <tr><th>Broadcast</th><td class="mono"><?= View::e($info['broadcast']) ?></td></tr>
        <tr><th>Netmask</th><td class="mono"><?= View::e($info['netmask']) ?></td></tr>
        <tr><th>Wildcard</th><td class="mono"><?= View::e($info['wildcard']) ?></td></tr>
        <tr><th>Usable range</th><td class="mono"><?= View::e($info['usable_range']) ?>
            <?php if ($canCopyIps): ?>
                <button type="button" class="copy-ips" id="copy-usable"
                        data-first="<?= $uFirst ?>" data-last="<?= $uLast ?>"
                        title="Copy all <?= number_format($uCount) ?> assignable IPs (excludes network, gateway &amp; broadcast), one per line">Copy</button>
            <?php endif; ?>
        </td></tr>
        <tr><th>Total addresses</th><td class="mono"><?= number_format((int)$info['total']) ?></td></tr>
        <tr><th>Usable addresses</th><td class="mono"><?= number_format((int)$info['usable']) ?></td></tr>
        <tr><th>Per-IP overrides</th><td class="mono"><?= number_format((int)$ip_page['override_count']) ?></td></tr>
    <?php endif; ?>
    </table>
</section>

</div>

<?php if ($isV6): ?>
<h2 style="margin-top:1.5rem;">Addresses</h2>
<section class="card" style="max-width:640px;">
    <p class="muted small" style="margin-top:0;">
        An IPv6 block is far too large to list. To customize a single address, enter it
        below — it must fall inside <span class="mono"><?= View::e($info['cidr']) ?></span>.
    </p>
    <form id="v6-addr-form">
        <div class="field">
            <label>Address</label>
            <input type="text" name="addr" class="mono" placeholder="<?= View::e($info['network']) ?>" autocomplete="off">
        </div>
        <button type="submit" class="primary">Edit address…</button>
    </form>
</section>
<?php else: ?>
<?php $ptrOn = \App\Auth::showPtr(); ?>
<div style="display:flex; align-items:center; gap:1rem; margin-top:1.5rem;">
    <h2 style="margin:0;">IPs</h2>
    <form method="post" action="/prefs/ptr" style="margin-left:auto;">
        <input type="hidden" name="csrf" value="<?= View::e($csrf) ?>">
        <input type="hidden" name="on"   value="<?= $ptrOn ? '0' : '1' ?>">
        <input type="hidden" name="next" value="<?= View::e($_SERVER['REQUEST_URI'] ?? ('/subnets/' . $id)) ?>">
        <button type="submit" class="btn" title="Show a reverse-DNS (PTR) column, fetched live from PowerDNS. Saved to your account.">
            PTR: <?= $ptrOn ? 'on' : 'off' ?>
        </button>
    </form>
</div>
<div id="ip-results">
    <?php View::fragment('subnets/_ips', ['subnet' => $subnet, 'ip_page' => $ip_page]); ?>
</div>
<?php endif; ?>
