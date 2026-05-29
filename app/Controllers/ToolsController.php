<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\View;

/**
 * The IP tools (CIDR calculator, contains/enclosing/overlap/split previews)
 * were archived on 2026-05-29 — see archive/tools-v1/. This stub keeps the
 * /tools page and nav link alive but renders inert "archived" cards.
 */
final class ToolsController
{
    public static function index(): void
    {
        Auth::requireLogin();
        View::render('tools/index', ['title' => 'IP tools']);
    }
}
