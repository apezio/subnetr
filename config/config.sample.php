<?php
// Copy to config/config.php. config.php is gitignored.
return [
    'db' => [
        // Lives outside the document root. Make sure the php-fpm user can read/write it
        // and its directory (chown apache:apache var/, chmod 750).
        'path' => dirname(__DIR__) . '/var/subnetr.db',
    ],
    'session' => [
        'name'              => 'subnetr_sid',
        // Stay signed in for a sliding 30 days: the cookie + idle window renew on
        // every visit, so you only re-auth after 30 days away (or 60 days total).
        'cookie_seconds'    => 30 * 24 * 3600,
        'idle_seconds'      => 30 * 24 * 3600,
        'absolute_seconds'  => 60 * 24 * 3600,
    ],
    'login' => [
        'max_per_ip_per_window'   => 5,
        'max_per_user_per_window' => 5,
        'window_seconds'          => 15 * 60,
    ],
];
