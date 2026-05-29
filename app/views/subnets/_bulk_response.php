<?php
use App\View;
/** @var array{kind:string,msg:string} $banner */
/** @var array<string,mixed> $params */
/** @var array<string,mixed> $result */
?>
<div class="flash <?= View::e($banner['kind']) ?>"><?= View::e($banner['msg']) ?></div>
<?php View::fragment('subnets/_table', ['params' => $params, 'result' => $result]); ?>
