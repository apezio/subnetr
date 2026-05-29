<?php
use App\View;
/** @var array<string,mixed> $params */
/** @var array<string,mixed> $result */
/** @var list<array<string,mixed>> $admins */
/** @var list<string> $entity_types */
?>
<h1>Audit log</h1>

<form id="audit-filters" class="filterbar"
      hx-get="/audit/_table"
      hx-target="#audit-results"
      hx-push-url="true"
      hx-trigger="input changed delay:250ms from:input, change from:select">
    <label class="muted small">Admin
        <select name="admin_id">
            <option value="">any</option>
            <?php foreach ($admins as $a): ?>
                <option value="<?= (int)$a['id'] ?>" <?= (int)($params['admin_id'] ?? 0) === (int)$a['id'] ? 'selected' : '' ?>>
                    <?= View::e($a['username']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="muted small">Entity
        <select name="entity_type">
            <?php foreach ($entity_types as $t): ?>
                <option value="<?= $t ?>" <?= $params['entity_type'] === $t ? 'selected' : '' ?>><?= $t ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="muted small">Action contains
        <input type="text" name="action_like" value="<?= View::e((string)$params['action_like']) ?>"
               placeholder="subnet.split" style="min-width:160px;">
    </label>
    <label class="muted small">From
        <input type="date" name="from" value="<?= View::e((string)$params['from']) ?>">
    </label>
    <label class="muted small">To
        <input type="date" name="to" value="<?= View::e((string)$params['to']) ?>">
    </label>
    <input type="hidden" name="page" value="1">
    <a href="/audit" class="muted small" style="margin-left:auto;">Reset</a>
</form>

<div id="audit-results">
    <?php View::fragment('audit/_table', ['params' => $params, 'result' => $result]); ?>
</div>
