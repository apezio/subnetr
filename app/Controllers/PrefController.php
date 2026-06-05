<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Db;
use App\Session;

/**
 * Per-admin UI preferences. Small POST endpoints that persist a setting on the
 * current admin's row; the client refreshes the affected view afterwards.
 */
final class PrefController
{
    /**
     * Set the current admin's "show IPv6" preference, then redirect back to the
     * page they toggled from. Body: on=1|0, next=<local path>.
     */
    public static function setIpv6(): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $on = ((string) ($_POST['on'] ?? '') === '1') ? 1 : 0;
        Db::exec(
            'UPDATE admins SET show_ipv6 = :v WHERE id = :id',
            ['v' => $on, 'id' => Auth::currentId()]
        );

        // Only allow local redirects (leading single slash, not "//host").
        $next = (string) ($_POST['next'] ?? '/subnets');
        if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//')) {
            $next = '/subnets';
        }
        header('Location: ' . $next, true, 302);
    }

    /**
     * Set the current admin's "show PTR" preference, then redirect back to the
     * subnet page they toggled from. Body: on=1|0, next=<local path>.
     */
    public static function setPtr(): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $on = ((string) ($_POST['on'] ?? '') === '1') ? 1 : 0;
        Db::exec(
            'UPDATE admins SET show_ptr = :v WHERE id = :id',
            ['v' => $on, 'id' => Auth::currentId()]
        );

        // Only allow local redirects (leading single slash, not "//host").
        $next = (string) ($_POST['next'] ?? '/subnets');
        if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//')) {
            $next = '/subnets';
        }
        header('Location: ' . $next, true, 302);
    }
}
