<?php
use App\View;
/** @var array<string,mixed> $subnet */
/** @var array<string,string> $input */
/** @var array<string,string> $errors */
$id = (int) $subnet['id'];
?>
<h1>Edit <span class="mono"><?= View::e($input['cidr']) ?></span></h1>
<p class="muted"><a href="/subnets/<?= $id ?>">&larr; back to subnet</a></p>
<?php View::fragment('subnets/_form', [
    'input' => $input, 'errors' => $errors,
    'action' => "/subnets/$id", 'submit' => 'Save changes', 'isEdit' => true,
]); ?>
