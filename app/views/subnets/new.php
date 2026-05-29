<?php
use App\View;
/** @var array<string,string> $input */
/** @var array<string,string> $errors */
?>
<h1>New subnet</h1>
<p class="muted"><a href="/subnets">&larr; back to list</a></p>
<?php View::fragment('subnets/_form', [
    'input' => $input, 'errors' => $errors,
    'action' => '/subnets', 'submit' => 'Create subnet', 'isEdit' => false,
]); ?>
