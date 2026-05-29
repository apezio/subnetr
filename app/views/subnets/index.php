<?php
use App\View;
/** @var array{kind:string,msg:string}|null $flash */
/** @var array<string,mixed> $params */
/** @var array<string,mixed> $result */
?>
<div style="display:flex; align-items:center; gap:1rem;">
    <h1 style="margin:0;">Subnets</h1>
    <?php View::fragment('subnets/_usage', ['result' => $result]); ?>
    <?php $ipv6On = \App\Auth::showIpv6(); ?>
    <form method="post" action="/prefs/ipv6" style="margin-left:auto;">
        <input type="hidden" name="csrf" value="<?= View::e(\App\Session::csrfToken()) ?>">
        <input type="hidden" name="on"   value="<?= $ipv6On ? '0' : '1' ?>">
        <input type="hidden" name="next" value="<?= View::e($_SERVER['REQUEST_URI'] ?? '/subnets') ?>">
        <button type="submit" class="btn" title="Show and handle IPv6 subnets in this list. Saved to your account.">
            IPv6: <?= $ipv6On ? 'on' : 'off' ?>
        </button>
    </form>
    <a href="/subnets/new" class="btn">+ New subnet</a>
</div>

<?php if ($flash): ?>
    <div class="flash <?= View::e($flash['kind']) ?>"><?= View::e($flash['msg']) ?></div>
<?php endif; ?>

<form id="filters" class="filterbar"
      hx-get="/subnets/_table"
      hx-target="#results"
      hx-push-url="true"
      hx-trigger="input changed delay:250ms from:input[type=search],
                  change from:select,
                  keyup[key=='Enter'] from:input[type=search]">
    <input type="search" name="q" value="<?= View::e($params['q']) ?>"
           placeholder="Search CIDR, IP, description… (e.g. “199.87 free”)"
           autocomplete="off" autofocus
           style="min-width:280px;">

    <label class="muted small">Size
        <input type="search" name="size" value="<?= View::e($params['size']) ?>"
               placeholder="/24, &gt;/24, &lt;/25" autocomplete="off"
               title="Exact /24, or compare by size: &gt;/24 (larger), &lt;/24 (smaller), &gt;=/24, &lt;=/24"
               style="width:7em;">
    </label>

    <label class="muted small">Status
        <select name="status">
            <?php foreach ([
                'any'       => 'any',
                'available' => 'available',
                'assigned'  => 'assigned',
                'reserved'  => 'reserved',
                'mergeable' => 'Can be merged',
            ] as $val => $lbl): ?>
                <option value="<?= $val ?>" <?= $params['status'] === $val ? 'selected' : '' ?>><?= $lbl ?></option>
            <?php endforeach; ?>
        </select>
    </label>

    <input type="hidden" name="sort" value="<?= View::e($params['sort']) ?>">
    <input type="hidden" name="page" value="1">

    <a href="/subnets" class="muted small" style="margin-left:auto;">Reset</a>
</form>

<div id="results">
    <?php View::fragment('subnets/_table', ['params' => $params, 'result' => $result]); ?>
</div>

<div id="bulkbar" class="bulkbar" hidden>
    <span><span id="bulkbar-count">0</span> selected</span>
    <span id="bulkbar-usage" class="ipusage"></span>

    <div class="bulkbar-actions">
        <button type="button" id="copy-cidrs"
                title="Copy the selected subnets to the clipboard, one CIDR per line">Copy CIDRs</button>
        <button type="button" data-bulk-action="status">Set status…</button>
        <button type="button" data-bulk-action="description">Edit description…</button>
        <button type="button" data-bulk-action="assignment">Edit assignment…</button>
        <button type="button" data-bulk-action="merge">Merge…</button>
        <button type="button" data-bulk-action="delete" class="danger">Delete…</button>
        <button type="button" id="bulkbar-clear">Clear</button>
    </div>

    <?php
    $csrf = \App\Session::csrfToken();
    $hxFormAttrs = 'hx-post="/subnets/_bulk" hx-target="#results" hx-swap="innerHTML"';
    ?>

    <form id="bulk-status-form"      class="bulk-panel" hidden <?= $hxFormAttrs ?>>
        <input type="hidden" name="csrf"   value="<?= View::e($csrf) ?>">
        <input type="hidden" name="action" value="status">
        <label>New status
            <select name="new_status">
                <option value="available">available</option>
                <option value="assigned">assigned</option>
                <option value="reserved">reserved</option>
            </select>
        </label>
        <button type="submit" class="primary">Apply to selection</button>
        <button type="button" data-bulk-cancel>Cancel</button>
    </form>

    <form id="bulk-description-form" class="bulk-panel" hidden <?= $hxFormAttrs ?>>
        <input type="hidden" name="csrf"   value="<?= View::e($csrf) ?>">
        <input type="hidden" name="action" value="description">
        <label>Mode
            <select name="mode">
                <option value="replace">replace</option>
                <option value="prefix">prefix</option>
                <option value="suffix">suffix</option>
                <option value="clear">clear (wipe)</option>
            </select>
        </label>
        <input type="text" name="text" maxlength="100" placeholder="description text" style="min-width:240px;">
        <button type="submit" class="primary">Apply to selection</button>
        <button type="button" data-bulk-cancel>Cancel</button>
    </form>

    <form id="bulk-assignment-form"  class="bulk-panel" hidden <?= $hxFormAttrs ?>>
        <input type="hidden" name="csrf"   value="<?= View::e($csrf) ?>">
        <input type="hidden" name="action" value="assignment">
        <label>Mode
            <select name="mode">
                <option value="replace">replace</option>
                <option value="prefix">prefix</option>
                <option value="suffix">suffix</option>
                <option value="clear">clear (wipe)</option>
            </select>
        </label>
        <input type="text" name="text" maxlength="255" placeholder="assignment text" style="min-width:240px;">
        <button type="submit" class="primary">Apply to selection</button>
        <button type="button" data-bulk-cancel>Cancel</button>
    </form>

    <form id="bulk-merge-form"       class="bulk-panel" hidden <?= $hxFormAttrs ?>>
        <input type="hidden" name="csrf"   value="<?= View::e($csrf) ?>">
        <input type="hidden" name="action" value="merge">
        <span class="muted small">Joins each selected pair of aligned siblings into its parent block. Subnets whose sibling isn't also selected are skipped.</span>
        <button type="submit" class="primary">Merge selected pairs</button>
        <button type="button" data-bulk-cancel>Cancel</button>
    </form>

    <form id="bulk-delete-form"      class="bulk-panel" hidden <?= $hxFormAttrs ?>>
        <input type="hidden" name="csrf"   value="<?= View::e($csrf) ?>">
        <input type="hidden" name="action" value="delete">
        <label>Type <code data-delete-expected>DELETE 0 subnets</code> to confirm
            <input type="text" name="confirm_text" placeholder="" autocomplete="off" style="min-width:260px;">
        </label>
        <button type="submit" class="danger">Delete selection</button>
        <button type="button" data-bulk-cancel>Cancel</button>
    </form>
</div>
