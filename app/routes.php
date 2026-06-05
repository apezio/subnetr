<?php
declare(strict_types=1);

use App\View;
use App\Auth;
use App\Controllers\AuthController;
use App\Controllers\AdminController;
use App\Controllers\SubnetController;
use App\Controllers\IpController;
use App\Controllers\ToolsController;
use App\Controllers\AuditController;
use App\Controllers\PrefController;
use App\Controllers\Api\SubnetApiController;

/** @var App\Router $router */

$router->get('/healthz', function (): void {
    header('Content-Type: text/plain; charset=utf-8');
    echo "ok\n";
});

$router->get('/login',  [AuthController::class, 'loginForm']);
$router->post('/login', [AuthController::class, 'loginSubmit']);
$router->post('/logout', [AuthController::class, 'logout']);

$router->get('/', function (): void {
    Auth::requireLogin();
    header('Location: /subnets', true, 302);
});

$router->get('/subnets',                 [SubnetController::class, 'index']);
$router->get('/subnets/_table',          [SubnetController::class, 'tableFragment']);
$router->post('/subnets/_copy',          [SubnetController::class, 'copySelected']);
$router->post('/subnets/_bulk',          [SubnetController::class, 'bulk']);
$router->get('/subnets/new',             [SubnetController::class, 'newForm']);
$router->post('/subnets',                [SubnetController::class, 'create']);
$router->get('/subnets/{id}',            [SubnetController::class, 'show']);
$router->get('/subnets/{id}/_ips',       [SubnetController::class, 'ipsFragment']);
$router->get('/subnets/{id}/edit',       [SubnetController::class, 'editForm']);
$router->post('/subnets/{id}',           [SubnetController::class, 'update']);
$router->post('/subnets/{id}/delete',    [SubnetController::class, 'delete']);
$router->post('/subnets/{id}/description', [SubnetController::class, 'updateDescription']);
$router->get('/subnets/{id}/split',          [SubnetController::class, 'splitForm']);
$router->get('/subnets/{id}/split/_preview', [SubnetController::class, 'splitPreviewFragment']);
$router->post('/subnets/{id}/split',         [SubnetController::class, 'split']);
$router->get('/subnets/{id}/join',           [SubnetController::class, 'joinForm']);
$router->post('/subnets/{id}/join',          [SubnetController::class, 'join']);

// JSON API (Stage 12): bearer-token authenticated, keyed by CIDR query/body.
$router->get('/api/subnets',              [SubnetApiController::class, 'show']);
$router->post('/api/subnets/description', [SubnetApiController::class, 'updateDescription']);

$router->get('/ips/{ip}/edit',           [IpController::class, 'editForm']);
$router->post('/ips/{ip}',               [IpController::class, 'update']);
$router->post('/ips/{ip}/delete',        [IpController::class, 'delete']);

// IP tools archived 2026-05-29 (see archive/tools-v1/); /tools serves a placeholder.
$router->get('/tools',                  [ToolsController::class, 'index']);

$router->post('/prefs/ipv6',            [PrefController::class, 'setIpv6']);
$router->post('/prefs/ptr',             [PrefController::class, 'setPtr']);

$router->get('/audit',                  [AuditController::class, 'index']);
$router->get('/audit/_table',           [AuditController::class, 'tableFragment']);

$router->get('/admins',                 [AdminController::class, 'index']);
$router->post('/admins',                [AdminController::class, 'create']);
$router->post('/admins/{id}',           [AdminController::class, 'update']);
$router->post('/admins/{id}/disable',   [AdminController::class, 'disable']);
