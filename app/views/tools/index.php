<?php
use App\View;
/**
 * The IP tools were archived 2026-05-29 (originals in archive/tools-v1/).
 * The cards are kept for layout familiarity but each is an inert "archived"
 * stub — no forms, no /tools/* endpoints (those routes were removed).
 */
$cards = [
    'CIDR calculator',
    'Is IP in subnet?',
    'Find enclosing managed subnet',
    'Overlap detector',
    'Split preview',
];
?>
<h1>IP tools</h1>
<p class="muted small">These tools have been archived and are no longer available.</p>

<div class="tools-grid">
    <?php foreach ($cards as $title): ?>
    <section class="card tool-archived">
        <h2 style="margin-top:0;"><?= View::e($title) ?></h2>
        <p class="muted"><span class="tool-archived-tag">Archived</span></p>
    </section>
    <?php endforeach; ?>
</div>
