<?php
use App\View;
use App\Auth;
/** @var string $content */
/** @var string|null $title */
$title = $title ?? 'Subnetr';
$me = Auth::current();
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf" content="<?= View::e(\App\Session::csrfToken()) ?>">
<title><?= View::e($title) ?> · Subnetr</title>
<link rel="icon" href="data:,">
<script>(function(){try{var t=localStorage.getItem('subnetr-theme');if(t==='light'||t==='dark')document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>
<link rel="stylesheet" href="/css/app.css?v=21">
<script src="/js/htmx.min.js" defer></script>
<script src="/js/app.js?v=13" defer></script>
</head>
<body>
<header class="topbar">
    <a class="brand" href="/subnets">Subnetr</a>
    <nav>
        <a href="/subnets">Subnets</a>
        <a href="/tools">Tools</a>
        <a href="/audit">Audit</a>
        <a href="/admins">Admins</a>
    </nav>
    <div class="who">
        <button type="button" id="theme-toggle" class="theme-toggle"
                title="Toggle light / dark theme" aria-label="Toggle light / dark theme"></button>
        <?php if ($me): ?>
            <span><?= View::e($me['display_name']) ?></span>
            <form method="post" action="/logout" class="inline">
                <input type="hidden" name="csrf" value="<?= View::e(\App\Session::csrfToken()) ?>">
                <button type="submit" class="link">Sign out</button>
            </form>
        <?php endif; ?>
    </div>
</header>
<main>
<?= $content ?>
</main>
</body>
</html>
