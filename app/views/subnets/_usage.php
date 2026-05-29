<?php
/** @var array<string,mixed> $result */
/** @var bool $oob */
$st       = $result['stats'] ?? ['total_ips' => 0, 'used_ips' => 0];
$totalIps = (int) $st['total_ips'];
$usedIps  = (int) $st['used_ips'];
$usePct   = $totalIps > 0 ? (int) round($usedIps / $totalIps * 100) : 0;
$oob      = !empty($oob);
?>
<div id="ip-usage" class="ipusage"<?= $oob ? ' hx-swap-oob="true"' : '' ?>
     title="<?= number_format($usedIps) ?> of <?= number_format($totalIps) ?> addresses in this view are in use (status not available)">
    <span class="muted small">IP usage</span>
    <span class="ipbar"><span class="ipbar-fill" style="width:<?= $usePct ?>%"></span></span>
    <span class="ipusage-text"><?= number_format($usedIps) ?> / <?= number_format($totalIps) ?> used (<?= $usePct ?>%)</span>
</div>
