<?php
use App\View;
use App\Session;
/** @var string $next */
/** @var string|null $error */
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in · Subnetr</title>
<link rel="icon" href="data:,">
<link rel="stylesheet" href="/css/app.css?v=3">
</head>
<body>
<div class="login-wrap">
    <form method="post" action="/login" class="card">
        <h1 style="margin:0 0 0.25rem;">Sign in</h1>
        <p class="muted" style="margin:0;">Subnetr admin</p>
        <?php if ($error): ?>
            <div class="flash error"><?= View::e($error) ?></div>
        <?php endif; ?>
        <label>Username
            <input type="text" name="username" autofocus autocomplete="username" required maxlength="64">
        </label>
        <label>Password
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <input type="hidden" name="next" value="<?= View::e($next) ?>">
        <input type="hidden" name="csrf" value="<?= View::e(Session::csrfToken()) ?>">
        <button type="submit" class="primary">Sign in</button>
    </form>
</div>
</body>
</html>
