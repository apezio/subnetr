<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Db;
use App\View;

final class AuditController
{
    private const PER_PAGE     = 100;
    private const ENTITY_TYPES = ['any', 'subnet', 'ip', 'admin', 'auth', 'bulk', 'import'];

    public static function index(): void
    {
        Auth::requireLogin();
        $params = self::filterParams();
        $result = self::queryList($params);
        $admins = Db::all('SELECT id, username, display_name FROM admins ORDER BY username');
        View::render('audit/index', [
            'title'  => 'Audit log',
            'params' => $params,
            'result' => $result,
            'admins' => $admins,
            'entity_types' => self::ENTITY_TYPES,
        ]);
    }

    public static function tableFragment(): void
    {
        Auth::requireLogin();
        $params = self::filterParams();
        $result = self::queryList($params);
        View::fragment('audit/_table', ['params' => $params, 'result' => $result]);
    }

    /**
     * @return array{admin_id:?int,entity_type:string,action_like:string,from:string,to:string,page:int}
     */
    private static function filterParams(): array
    {
        $adminIdRaw = (string) ($_GET['admin_id'] ?? '');
        $entityType = (string) ($_GET['entity_type'] ?? 'any');
        if (!in_array($entityType, self::ENTITY_TYPES, true)) $entityType = 'any';
        $actionLike = trim((string) ($_GET['action_like'] ?? ''));
        $from = trim((string) ($_GET['from'] ?? ''));
        $to   = trim((string) ($_GET['to']   ?? ''));
        $page = max(1, (int) ($_GET['page'] ?? 1));

        return [
            'admin_id'    => ($adminIdRaw !== '' && ctype_digit($adminIdRaw)) ? (int) $adminIdRaw : null,
            'entity_type' => $entityType,
            'action_like' => $actionLike,
            'from'        => $from,
            'to'          => $to,
            'page'        => $page,
        ];
    }

    /**
     * @param array<string,mixed> $p
     * @return array{rows:list<array<string,mixed>>, page:int, per_page:int, total:int, total_pages:int}
     */
    private static function queryList(array $p): array
    {
        $where  = ['1=1'];
        $binds  = [];

        if ($p['admin_id'] !== null) {
            $where[] = 'a.admin_id = :admin_id';
            $binds['admin_id'] = $p['admin_id'];
        }
        if ($p['entity_type'] !== 'any') {
            $where[] = 'a.entity_type = :entity_type';
            $binds['entity_type'] = $p['entity_type'];
        }
        if ($p['action_like'] !== '') {
            $where[] = 'a.action LIKE :action_like';
            $binds['action_like'] = '%' . $p['action_like'] . '%';
        }
        if ($p['from'] !== '') {
            $where[] = 'a.ts >= :from';
            $binds['from'] = $p['from'] . ' 00:00:00';
        }
        if ($p['to'] !== '') {
            $where[] = 'a.ts <= :to';
            $binds['to'] = $p['to'] . ' 23:59:59';
        }

        $whereSql = implode(' AND ', $where);

        $total = (int) Db::row("SELECT COUNT(*) AS c FROM audit_log a WHERE $whereSql", $binds)['c'];
        $perPage = self::PER_PAGE;
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($p['page'], $totalPages);
        $offset = ($page - 1) * $perPage;

        $rows = Db::all(
            "SELECT a.id, a.ts, a.action, a.entity_type, a.entity_ref, a.summary,
                    a.before_json, a.after_json,
                    adm.username  AS admin_username,
                    adm.display_name AS admin_display_name
             FROM audit_log a
             LEFT JOIN admins adm ON adm.id = a.admin_id
             WHERE $whereSql
             ORDER BY a.ts DESC, a.id DESC
             LIMIT :lim OFFSET :off",
            $binds + ['lim' => $perPage, 'off' => $offset]
        );

        return [
            'rows'        => $rows,
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => $totalPages,
        ];
    }
}
