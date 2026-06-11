<?php
declare(strict_types=1);

namespace App\Controllers;

use App\AuditLog;
use App\Auth;
use App\Db;
use App\IpMath;
use App\IpMath6;
use App\PtrLookup;
use App\Session;
use App\View;

final class SubnetController
{
    private const STATUSES    = ['available', 'assigned', 'reserved'];
    private const DESC_MAX    = 100;
    private const ASSIGN_MAX  = 255;
    private const NOTES_MAX   = 10000;
    private const PER_PAGE    = 500;
    public  const IP_PAGE_SIZE = 256;
    private const MAX_SPLIT_DELTA_V6 = 10;   // ≤ 2^10 = 1024 children per v6 split

    public static function index(): void
    {
        Auth::requireLogin();
        $params = self::filterParams();
        $result = self::queryList($params);
        View::render('subnets/index', [
            'title'   => 'Subnets',
            'flash'   => self::popFlash(),
            'params'  => $params,
            'result'  => $result,
        ]);
    }

    public static function tableFragment(): void
    {
        Auth::requireLogin();

        // This endpoint returns a bare partial meant to be swapped into #results by
        // htmx. htmx pushes this URL into the address bar, so a manual refresh or
        // bookmark hits it as a full-page request — which would render the table with
        // no layout or CSS. Detect that (no HX-Request header) and bounce to the
        // canonical /subnets page, preserving the current filters/sort/page.
        if (($_SERVER['HTTP_HX_REQUEST'] ?? '') !== 'true') {
            $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
            header('Location: /subnets' . ($qs !== '' ? '?' . $qs : ''), true, 302);
            return;
        }

        $params = self::filterParams();
        $result = self::queryList($params);
        View::fragment('subnets/_table', [
            'params' => $params,
            'result' => $result,
        ]);
        // The IP-usage summary lives next to the "Subnets" heading (outside #results).
        // Push it out-of-band so it refreshes with each filter/search swap.
        View::fragment('subnets/_usage', [
            'result' => $result,
            'oob'    => true,
        ]);
    }

    public static function newForm(): void
    {
        Auth::requireLogin();
        View::render('subnets/new', [
            'title'  => 'New subnet',
            'errors' => [],
            'input'  => self::defaultInput(),
        ]);
    }

    public static function create(): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $input = self::readInput();
        $errors = self::validate($input);
        if ($errors !== []) {
            http_response_code(422);
            View::render('subnets/new', [
                'title' => 'New subnet',
                'errors' => $errors,
                'input' => $input,
            ]);
            return;
        }

        $cidr = IpMath::parseCidrAny($input['cidr']);
        if ($cidr === null) {
            http_response_code(500);
            echo 'Validation race';
            return;
        }
        $isV6 = ($cidr['family'] === 'v6');

        // Overlap check uses the int columns for v4 and the BLOB columns for v6.
        $clash = $isV6
            ? Db::row(
                'SELECT id, prefix, start_v6 FROM subnets
                 WHERE family = "v6" AND start_v6 <= :end AND end_v6 >= :start
                 LIMIT 1',
                ['start' => $cidr['start_bin'], 'end' => $cidr['end_bin']]
            )
            : Db::row(
                'SELECT id, prefix, start_addr FROM subnets
                 WHERE family = "v4" AND start_addr <= :end AND end_addr >= :start
                 LIMIT 1',
                ['start' => $cidr['start'], 'end' => $cidr['end']]
            );
        if ($clash !== null) {
            $clashCidr = $isV6
                ? IpMath6::formatCidr((string)$clash['start_v6'], (int)$clash['prefix'])
                : IpMath::formatCidr((int)$clash['start_addr'], (int)$clash['prefix']);
            $errors['cidr'] = "Overlaps existing subnet $clashCidr (id #{$clash['id']}).";
            http_response_code(409);
            View::render('subnets/new', [
                'title' => 'New subnet',
                'errors' => $errors,
                'input' => $input,
            ]);
            return;
        }

        $now = Db::now();
        $me  = Auth::currentId();
        // v6 rows keep start_addr/end_addr at the 0 sentinel and carry their bounds
        // in start_v6/end_v6; v4 rows do the reverse.
        Db::exec(
            'INSERT INTO subnets
                (family, prefix, start_addr, end_addr, start_v6, end_v6,
                 description, status, assignment, notes,
                 created_at, modified_at, modified_by)
             VALUES
                (:f, :p, :s, :e, :s6, :e6,
                 :desc, :status, :assign, :notes,
                 :t, :t, :me)',
            [
                'f'      => $cidr['family'],
                'p'      => $cidr['prefix'],
                's'      => $isV6 ? 0 : $cidr['start'],
                'e'      => $isV6 ? 0 : $cidr['end'],
                's6'     => $isV6 ? $cidr['start_bin'] : null,
                'e6'     => $isV6 ? $cidr['end_bin'] : null,
                'desc'   => $input['description'],
                'status' => $input['status'],
                'assign' => $input['assignment'],
                'notes'  => $input['notes'] === '' ? null : $input['notes'],
                't'      => $now,
                'me'     => $me,
            ]
        );
        $id = (int) Db::pdo()->lastInsertId();
        $label = self::cidrLabel($cidr);
        AuditLog::record(
            'subnet.create',
            'subnet',
            $label,
            "Created subnet " . $label,
            $me,
            null,
            [
                'id' => $id, 'family' => $cidr['family'], 'prefix' => $cidr['prefix'],
                'cidr' => $label,
                'description' => $input['description'],
                'status' => $input['status'],
                'assignment' => $input['assignment'],
                'notes' => $input['notes'],
            ]
        );

        self::flash('ok', 'Created ' . $label . '.');
        header("Location: /subnets/$id", true, 302);
    }

    /** @param array<string,string> $params */
    public static function show(array $params): void
    {
        Auth::requireLogin();
        $id = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        $info = self::computeInfo($row);
        if (self::isV6($row)) {
            // A v6 block can't be enumerated, so there is no IP list — just count
            // the per-address overrides that fall inside it for the summary.
            $ipPage = ['override_count' => (int) Db::row(
                'SELECT COUNT(*) AS c FROM ip_overrides_v6 WHERE ip BETWEEN :s AND :e',
                ['s' => (string) $row['start_v6'], 'e' => (string) $row['end_v6']]
            )['c']];
        } else {
            $page = max(1, (int) ($_GET['page'] ?? 1));
            $ipPage = self::loadIpsPage($row, $page);
        }

        $modifier = Db::row('SELECT username, display_name FROM admins WHERE id = :id', ['id' => $row['modified_by']]);

        View::render('subnets/show', [
            'title'     => $info['cidr'],
            'subnet'    => $row,
            'info'      => $info,
            'modifier'  => $modifier,
            'ip_page'   => $ipPage,
            'flash'     => self::popFlash(),
        ]);
    }

    /** @param array<string,string> $params */
    public static function ipsFragment(array $params): void
    {
        Auth::requireLogin();
        $id = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        $page = max(1, (int) ($_GET['page'] ?? 1));
        $ipPage = self::loadIpsPage($row, $page);

        View::fragment('subnets/_ips', [
            'subnet'  => $row,
            'ip_page' => $ipPage,
        ]);
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function computeInfo(array $row): array
    {
        $prefix = (int) $row['prefix'];
        if (self::isV6($row)) {
            // No broadcast/wildcard in IPv6, and the host count is astronomically
            // large, so the view shows only first/last address and the /prefix.
            $startBin = (string) $row['start_v6'];
            $endBin   = (string) $row['end_v6'];
            return [
                'family'    => 'v6',
                'cidr'      => IpMath6::formatCidr($startBin, $prefix),
                'network'   => IpMath6::binToIp($startBin),
                'last'      => IpMath6::binToIp($endBin),
                'count'     => IpMath6::addressCountLabel($prefix),
            ];
        }
        $start  = (int) $row['start_addr'];
        $end    = (int) $row['end_addr'];
        return [
            'family'    => 'v4',
            'cidr'      => IpMath::formatCidr($start, $prefix),
            'network'   => IpMath::intToIp($start),
            'broadcast' => IpMath::intToIp($end),
            'netmask'   => IpMath::intToIp(IpMath::netmask($prefix)),
            'wildcard'  => IpMath::intToIp(IpMath::wildcard($prefix)),
            'total'     => IpMath::blockSize($prefix),
            // "Usable" here = assignable hosts: excludes network, gateway (first host)
            // and broadcast. /31 and /32 have no reserved addresses.
            'usable'    => $prefix >= 31 ? IpMath::usableCount($prefix) : max(0, IpMath::blockSize($prefix) - 3),
            'usable_range' => $prefix >= 31
                ? IpMath::intToIp($start) . ' – ' . IpMath::intToIp($end)
                : IpMath::intToIp($start + 2) . ' – ' . IpMath::intToIp($end - 1),
        ];
    }

    /**
     * Build one page of the IP list. Only rows for THIS page's IP range are
     * fetched from ip_overrides; defaults are synthesized in PHP. A /18
     * therefore reads at most 256 override rows per request, never 16k.
     *
     * @param array<string,mixed> $subnet
     * @return array{page:int,total_pages:int,page_size:int,start_addr:int,end_addr:int,page_start:int,page_end:int,rows:list<array<string,mixed>>,override_count:int}
     */
    private static function loadIpsPage(array $subnet, int $page): array
    {
        $start    = (int) $subnet['start_addr'];
        $end      = (int) $subnet['end_addr'];
        $total    = $end - $start + 1;
        $pageSize = self::IP_PAGE_SIZE;
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $page     = min(max(1, $page), $totalPages);

        $pageStart = $start + ($page - 1) * $pageSize;
        $pageEnd   = min($end, $pageStart + $pageSize - 1);

        $overrides = Db::all(
            'SELECT o.ip, o.status, o.assignment, o.notes,
                    o.modified_at, a.display_name AS modified_by_name, a.username AS modified_by_username
             FROM ip_overrides o
             LEFT JOIN admins a ON a.id = o.modified_by
             WHERE o.ip BETWEEN :s AND :e
             ORDER BY o.ip ASC',
            ['s' => $pageStart, 'e' => $pageEnd]
        );
        $byIp = [];
        foreach ($overrides as $o) {
            $byIp[(int) $o['ip']] = $o;
        }

        $rows = [];
        for ($ip = $pageStart; $ip <= $pageEnd; $ip++) {
            if (isset($byIp[$ip])) {
                $o = $byIp[$ip];
                $rows[] = [
                    'ip'          => $ip,
                    'ip_string'   => IpMath::intToIp($ip),
                    'is_override' => true,
                    'status'      => (string) $o['status'],
                    'assignment'  => (string) $o['assignment'],
                    'ptr'         => '',
                    'notes'       => $o['notes'] !== null ? (string) $o['notes'] : '',
                    'modified_at' => (string) $o['modified_at'],
                    'modified_by_name'     => $o['modified_by_name']     !== null ? (string) $o['modified_by_name']     : '',
                    'modified_by_username' => $o['modified_by_username'] !== null ? (string) $o['modified_by_username'] : '',
                ];
            } else {
                $rows[] = [
                    'ip'          => $ip,
                    'ip_string'   => IpMath::intToIp($ip),
                    'is_override' => false,
                    'status'      => 'available',
                    'assignment'  => '',
                    'ptr'         => '',
                    'notes'       => '',
                    'modified_at' => '',
                    'modified_by_name'     => '',
                    'modified_by_username' => '',
                ];
            }
        }

        // PTR column: opt-in per admin. One batched PowerDNS fetch for this page's
        // reverse zone(s) (a /24 = one request), merged onto rows by IP. Best-effort:
        // a missing config or unreachable server leaves the cells blank.
        $ptrEnabled = Auth::showPtr();
        if ($ptrEnabled) {
            $ptrByIp = PtrLookup::forRange($pageStart, $pageEnd);
            if ($ptrByIp !== []) {
                foreach ($rows as &$row) {
                    if (isset($ptrByIp[$row['ip']])) {
                        $row['ptr'] = $ptrByIp[$row['ip']];
                    }
                }
                unset($row);
            }
        }

        $overrideCount = (int) Db::row(
            'SELECT COUNT(*) AS c FROM ip_overrides WHERE ip BETWEEN :s AND :e',
            ['s' => $start, 'e' => $end]
        )['c'];

        return [
            'page'           => $page,
            'total_pages'    => $totalPages,
            'page_size'      => $pageSize,
            'start_addr'     => $start,
            'end_addr'       => $end,
            'page_start'     => $pageStart,
            'page_end'       => $pageEnd,
            'rows'           => $rows,
            'override_count' => $overrideCount,
            'ptr_enabled'    => $ptrEnabled,
        ];
    }

    /** @param array<string,string> $params */
    public static function editForm(array $params): void
    {
        Auth::requireLogin();
        $id = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        View::render('subnets/edit', [
            'title' => 'Edit ' . self::rowCidr($row),
            'subnet' => $row,
            'errors' => [],
            'input' => [
                'cidr'             => self::rowCidr($row),
                'description'      => (string) $row['description'],
                'status'           => (string) $row['status'],
                'assignment'       => (string) $row['assignment'],
                'notes'            => (string) ($row['notes'] ?? ''),
                'modified_at_seen' => (string) $row['modified_at'],
            ],
        ]);
    }

    /** @param array<string,string> $params */
    public static function update(array $params): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $id = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        $input = self::readInput();
        $input['modified_at_seen'] = (string) ($_POST['modified_at_seen'] ?? '');
        $errors = self::validate($input);

        if ($errors === [] && $input['modified_at_seen'] !== (string) $row['modified_at']) {
            $errors['_conflict'] = 'This subnet was modified by someone else since you opened it. Reload and re-apply your changes.';
        }

        $cidr = $errors === [] ? IpMath::parseCidrAny($input['cidr']) : null;
        $isV6 = $cidr !== null && $cidr['family'] === 'v6';

        if ($cidr !== null) {
            $clash = $isV6
                ? Db::row(
                    'SELECT id, prefix, start_v6 FROM subnets
                     WHERE family = "v6" AND start_v6 <= :end AND end_v6 >= :start AND id != :self
                     LIMIT 1',
                    ['start' => $cidr['start_bin'], 'end' => $cidr['end_bin'], 'self' => $id]
                )
                : Db::row(
                    'SELECT id, prefix, start_addr FROM subnets
                     WHERE family = "v4" AND start_addr <= :end AND end_addr >= :start AND id != :self
                     LIMIT 1',
                    ['start' => $cidr['start'], 'end' => $cidr['end'], 'self' => $id]
                );
            if ($clash !== null) {
                $clashCidr = $isV6
                    ? IpMath6::formatCidr((string)$clash['start_v6'], (int)$clash['prefix'])
                    : IpMath::formatCidr((int)$clash['start_addr'], (int)$clash['prefix']);
                $errors['cidr'] = 'Overlaps existing subnet ' . $clashCidr . " (id #{$clash['id']}).";
            }
        }

        if ($errors !== [] || $cidr === null) {
            http_response_code(422);
            View::render('subnets/edit', [
                'title' => 'Edit ' . self::rowCidr($row),
                'subnet' => $row,
                'errors' => $errors,
                'input' => $input,
            ]);
            return;
        }

        $now = Db::now();
        $me  = Auth::currentId();
        // Enqueue PTR cleanup only when this edit frees the subnet (non-available → available);
        // a normal edit (or re-assigning it) sets the flag back to 0. See freedToAvailable().
        $pcn = self::freedToAvailable((string) $row['status'], (string) $input['status']) ? 1 : 0;
        // family is part of the UPDATE so a subnet can even be retyped across families.
        Db::exec(
            'UPDATE subnets SET
                family = :f, prefix = :p, start_addr = :s, end_addr = :e, start_v6 = :s6, end_v6 = :e6,
                description = :desc, status = :status, assignment = :assign, notes = :notes,
                ptr_clear_needed = :pcn,
                modified_at = :t, modified_by = :me
             WHERE id = :id',
            [
                'f' => $cidr['family'], 'p' => $cidr['prefix'],
                's' => $isV6 ? 0 : $cidr['start'], 'e' => $isV6 ? 0 : $cidr['end'],
                's6' => $isV6 ? $cidr['start_bin'] : null, 'e6' => $isV6 ? $cidr['end_bin'] : null,
                'desc' => $input['description'], 'status' => $input['status'],
                'assign' => $input['assignment'],
                'notes' => $input['notes'] === '' ? null : $input['notes'],
                'pcn' => $pcn,
                't' => $now, 'me' => $me, 'id' => $id,
            ]
        );

        $before = [
            'cidr' => self::rowCidr($row),
            'description' => $row['description'], 'status' => $row['status'],
            'assignment' => $row['assignment'], 'notes' => $row['notes'],
        ];
        $after = [
            'cidr' => self::cidrLabel($cidr),
            'description' => $input['description'], 'status' => $input['status'],
            'assignment' => $input['assignment'], 'notes' => $input['notes'],
        ];
        AuditLog::record(
            'subnet.update',
            'subnet',
            $after['cidr'],
            'Updated ' . $before['cidr'] . ($before['cidr'] !== $after['cidr'] ? ' → ' . $after['cidr'] : ''),
            $me, $before, $after
        );

        self::flash('ok', 'Saved.');
        header("Location: /subnets/$id", true, 302);
    }

    /**
     * Inline edit of a single subnet's description from the list. Returns JSON so
     * the table cell can update in place without a full reload. Last-write-wins —
     * unlike the full edit form there's no optimistic-lock check on this quick edit.
     *
     * @param array<string,string> $params
     */
    public static function updateDescription(array $params): void
    {
        Auth::requireLogin();
        Session::requireCsrf();
        header('Content-Type: application/json; charset=utf-8');

        $id  = (int) ($params['id'] ?? 0);
        $row = Db::row('SELECT * FROM subnets WHERE id = :id', ['id' => $id]);
        if ($row === null) {
            http_response_code(404);
            echo json_encode(['error' => 'No such subnet.']);
            return;
        }

        $desc = trim((string) ($_POST['description'] ?? ''));
        if (mb_strlen($desc) > self::DESC_MAX) {
            http_response_code(422);
            echo json_encode(['error' => 'Description must be ≤ ' . self::DESC_MAX . ' characters.']);
            return;
        }

        if ($desc === (string) $row['description']) {
            echo json_encode(['description' => $desc]);
            return;
        }

        $now = Db::now();
        $me  = Auth::currentId();
        Db::exec(
            'UPDATE subnets SET description = :d, modified_at = :t, modified_by = :me WHERE id = :id',
            ['d' => $desc, 't' => $now, 'me' => $me, 'id' => $id]
        );
        AuditLog::record(
            'subnet.description', 'subnet',
            self::rowCidr($row),
            'Inline edit description', $me,
            ['description' => $row['description']],
            ['description' => $desc]
        );

        echo json_encode(['description' => $desc]);
    }

    /** @param array<string,string> $params */
    public static function delete(array $params): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $id = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        $cidr  = self::rowCidr($row);
        $me    = Auth::currentId();

        if (self::isV6($row)) {
            $s6 = (string) $row['start_v6'];
            $e6 = (string) $row['end_v6'];
            $cascadeCount = (int) Db::row(
                'SELECT COUNT(*) AS c FROM ip_overrides_v6 WHERE ip BETWEEN :s AND :e',
                ['s' => $s6, 'e' => $e6]
            )['c'];
            Db::transaction(function () use ($id, $s6, $e6): void {
                Db::exec('DELETE FROM ip_overrides_v6 WHERE ip BETWEEN :s AND :e', ['s' => $s6, 'e' => $e6]);
                Db::exec('DELETE FROM subnets WHERE id = :id', ['id' => $id]);
            });
        } else {
            $start = (int) $row['start_addr'];
            $end   = (int) $row['end_addr'];
            $cascadeCount = (int) Db::row(
                'SELECT COUNT(*) AS c FROM ip_overrides WHERE ip BETWEEN :s AND :e',
                ['s' => $start, 'e' => $end]
            )['c'];
            Db::transaction(function () use ($id, $start, $end): void {
                Db::exec('DELETE FROM ip_overrides WHERE ip BETWEEN :s AND :e',
                         ['s' => $start, 'e' => $end]);
                Db::exec('DELETE FROM subnets WHERE id = :id', ['id' => $id]);
            });
        }

        $summary = "Deleted $cidr"
            . ($cascadeCount > 0 ? " (cascaded $cascadeCount per-IP record" . ($cascadeCount === 1 ? '' : 's') . ')' : '');
        AuditLog::record(
            'subnet.delete', 'subnet', $cidr, $summary, $me,
            self::auditRow($row),
            ['cascaded_ip_overrides' => $cascadeCount]
        );

        self::flash('ok', $summary . '.');
        header('Location: /subnets', true, 302);
    }

    // ---- bulk actions --------------------------------------------------

    public static function bulk(): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $action = (string) ($_POST['action'] ?? '');
        $idsIn  = $_POST['ids'] ?? [];
        if (!is_array($idsIn) || $idsIn === []) {
            self::bulkResponse(['kind' => 'error', 'msg' => 'No subnets selected.']);
            return;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $idsIn), static fn ($v) => $v > 0)));
        if ($ids === []) {
            self::bulkResponse(['kind' => 'error', 'msg' => 'No valid subnet IDs.']);
            return;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::all("SELECT * FROM subnets WHERE id IN ($placeholders)", $ids);
        if (count($rows) !== count($ids)) {
            self::bulkResponse(['kind' => 'error', 'msg' => 'Some selected subnets no longer exist. Refresh and try again.']);
            return;
        }

        $now      = Db::now();
        $me       = Auth::currentId();
        $batch    = bin2hex(random_bytes(8));
        $count    = count($rows);
        $noun     = $count === 1 ? 'subnet' : 'subnets';

        switch ($action) {
            case 'status': {
                $newStatus = (string) ($_POST['new_status'] ?? '');
                if (!in_array($newStatus, self::STATUSES, true)) {
                    self::bulkResponse(['kind' => 'error', 'msg' => 'Invalid status.']);
                    return;
                }
                Db::transaction(function () use ($rows, $newStatus, $now, $me, $batch): void {
                    foreach ($rows as $row) {
                        if ((string)$row['status'] === $newStatus) continue;
                        // Enqueue PTR cleanup when this bulk change frees the subnet (→ available).
                        $pcn = self::freedToAvailable((string)$row['status'], $newStatus) ? 1 : 0;
                        Db::exec('UPDATE subnets SET status = :s, ptr_clear_needed = :pcn, modified_at = :t, modified_by = :me WHERE id = :id',
                            ['s' => $newStatus, 'pcn' => $pcn, 't' => $now, 'me' => $me, 'id' => (int)$row['id']]);
                        AuditLog::record(
                            'bulk.subnet.status.row', 'subnet',
                            self::rowCidr($row),
                            "Bulk status → $newStatus", $me,
                            ['status' => $row['status']],
                            ['status' => $newStatus, 'batch_uuid' => $batch]
                        );
                    }
                });
                AuditLog::record(
                    'bulk.subnet.status', 'bulk', $batch,
                    "Bulk status → $newStatus on $count $noun", $me,
                    null, ['count' => $count, 'subnet_ids' => array_map(static fn ($r) => (int)$r['id'], $rows), 'new_status' => $newStatus]
                );
                self::bulkResponse(['kind' => 'ok', 'msg' => "Set status=$newStatus on $count $noun."]);
                return;
            }

            case 'description':
            case 'assignment': {
                $field = $action;                        // 'description' or 'assignment'
                $max   = $field === 'description' ? self::DESC_MAX : self::ASSIGN_MAX;
                $mode  = (string) ($_POST['mode'] ?? 'replace');
                $text  = (string) ($_POST['text'] ?? '');
                if (!in_array($mode, ['replace', 'prefix', 'suffix', 'clear'], true)) {
                    self::bulkResponse(['kind' => 'error', 'msg' => "Invalid $field mode."]);
                    return;
                }
                Db::transaction(function () use ($rows, $field, $mode, $text, $max, $now, $me, $batch): void {
                    foreach ($rows as $row) {
                        $cur = (string) $row[$field];
                        $new = match ($mode) {
                            'replace' => $text,
                            'prefix'  => $text . $cur,
                            'suffix'  => $cur . $text,
                            'clear'   => '',          // wipe the field regardless of the text box
                        };
                        $new = mb_substr($new, 0, $max);
                        if ($new === $cur) continue;
                        Db::exec("UPDATE subnets SET $field = :v, modified_at = :t, modified_by = :me WHERE id = :id",
                            ['v' => $new, 't' => $now, 'me' => $me, 'id' => (int)$row['id']]);
                        AuditLog::record(
                            "bulk.subnet.$field.row", 'subnet',
                            self::rowCidr($row),
                            "Bulk $field $mode", $me,
                            [$field => $cur],
                            [$field => $new, 'batch_uuid' => $batch]
                        );
                    }
                });
                AuditLog::record(
                    "bulk.subnet.$field", 'bulk', $batch,
                    "Bulk $field ($mode) on $count $noun", $me,
                    null, ['count' => $count, 'mode' => $mode, 'text' => $text, 'subnet_ids' => array_map(static fn ($r) => (int)$r['id'], $rows)]
                );
                self::bulkResponse(['kind' => 'ok', 'msg' => "Bulk $field ($mode) applied to $count $noun."]);
                return;
            }

            case 'merge': {
                // Pair the selection by aligned sibling and join each pair whose BOTH
                // halves are selected. Anything without its sibling selected is skipped.
                $bySig = [];
                foreach ($rows as $r) {
                    $bySig[$r['family'] . '|' . (int)$r['prefix'] . '|' . (int)$r['start_addr']] = $r;
                }
                $seen  = [];
                $pairs = [];
                foreach ($rows as $r) {
                    $id = (int)$r['id'];
                    if (isset($seen[$id])) continue;
                    // Bulk merge is v4-only for now (v6 has no bulk support this phase);
                    // skipping also avoids the negative bit-shift for v6 prefixes > 32.
                    if ((string)$r['family'] === 'v6') continue;
                    $prefix = (int)$r['prefix'];
                    if ($prefix <= 0) continue;
                    $start = (int)$r['start_addr'];
                    $sibStart = $start ^ (1 << (32 - $prefix));
                    $sib = $bySig[$r['family'] . '|' . $prefix . '|' . $sibStart] ?? null;
                    if ($sib === null || isset($seen[(int)$sib['id']])) continue;
                    $seen[$id] = true;
                    $seen[(int)$sib['id']] = true;
                    // Order lower/upper so description merge reads "A / B" in address order.
                    $pairs[] = $start < $sibStart ? [$r, $sib] : [$sib, $r];
                }

                if ($pairs === []) {
                    self::bulkResponse(['kind' => 'error', 'msg' => 'No mergeable pairs in selection — select both halves of an aligned sibling pair.']);
                    return;
                }

                $descMax = self::DESC_MAX;
                $merged  = 0;
                Db::transaction(function () use ($pairs, $now, $me, $batch, $descMax, &$merged): void {
                    foreach ($pairs as [$a, $b]) {
                        $parentPrefix = (int)$a['prefix'] - 1;
                        $parentStart  = (int)$a['start_addr'] & IpMath::netmask($parentPrefix);
                        $parentEnd    = $parentStart + IpMath::blockSize($parentPrefix) - 1;

                        $description = ((string)$a['description'] === (string)$b['description'])
                            ? (string)$a['description']
                            : trim(mb_substr('merged: ' . $a['description'] . ' / ' . $b['description'], 0, $descMax));
                        $notes = (string)($a['notes'] ?? '');
                        if (((string)($b['notes'] ?? '')) !== '') {
                            $notes = $notes === '' ? (string)$b['notes'] : ($notes . "\n---\n" . (string)$b['notes']);
                        }

                        // Carry pending PTR cleanup to the parent — the flagged child
                        // rows are deleted below (merge is v4-only, no family gate needed).
                        $pcn = ((int)($a['ptr_clear_needed'] ?? 0) === 1 || (int)($b['ptr_clear_needed'] ?? 0) === 1) ? 1 : 0;

                        Db::exec(
                            'INSERT INTO subnets
                                (family, prefix, start_addr, end_addr,
                                 description, status, assignment, notes,
                                 created_at, modified_at, modified_by, ptr_clear_needed)
                             VALUES (:f, :p, :s, :e, :d, "available", "", :n, :t, :t, :me, :pcn)',
                            [
                                'f' => $a['family'], 'p' => $parentPrefix,
                                's' => $parentStart, 'e' => $parentEnd,
                                'd' => $description, 'n' => $notes !== '' ? $notes : null,
                                't' => $now, 'me' => $me, 'pcn' => $pcn,
                            ]
                        );
                        $parentId = (int) Db::pdo()->lastInsertId();
                        Db::exec('DELETE FROM subnets WHERE id IN (:a, :b)', ['a' => (int)$a['id'], 'b' => (int)$b['id']]);

                        $aCidr = IpMath::formatCidr((int)$a['start_addr'], (int)$a['prefix']);
                        $bCidr = IpMath::formatCidr((int)$b['start_addr'], (int)$b['prefix']);
                        $parentCidr = IpMath::formatCidr($parentStart, $parentPrefix);
                        AuditLog::record(
                            'bulk.subnet.merge.row', 'subnet', $parentCidr,
                            "Bulk merge $aCidr + $bCidr → $parentCidr", $me,
                            ['a' => (array)$a, 'b' => (array)$b],
                            ['id' => $parentId, 'cidr' => $parentCidr, 'batch_uuid' => $batch]
                        );
                        $merged++;
                    }
                });

                AuditLog::record(
                    'bulk.subnet.merge', 'bulk', $batch,
                    "Bulk merge: $merged pair" . ($merged === 1 ? '' : 's'), $me,
                    null, ['count' => $merged]
                );
                $skipped = $count - $merged * 2;
                $msg = "Merged $merged pair" . ($merged === 1 ? '' : 's')
                     . ' into ' . $merged . ' parent' . ($merged === 1 ? '' : 's') . '.';
                if ($skipped > 0) {
                    $msg .= " $skipped subnet" . ($skipped === 1 ? '' : 's') . ' skipped (no selected sibling).';
                }
                self::bulkResponse(['kind' => 'ok', 'msg' => $msg]);
                return;
            }

            case 'delete': {
                $expected = "DELETE $count $noun";
                $confirm  = trim((string) ($_POST['confirm_text'] ?? ''));
                if ($confirm !== $expected) {
                    self::bulkResponse(['kind' => 'error', 'msg' => "Type exactly '$expected' to confirm delete."]);
                    return;
                }
                $cascadeTotal = 0;
                Db::transaction(function () use ($rows, $batch, $me, &$cascadeTotal): void {
                    foreach ($rows as $row) {
                        if (self::isV6($row)) {
                            $s6 = (string)$row['start_v6']; $e6 = (string)$row['end_v6'];
                            $cascaded = (int) Db::row(
                                'SELECT COUNT(*) AS c FROM ip_overrides_v6 WHERE ip BETWEEN :s AND :e',
                                ['s' => $s6, 'e' => $e6]
                            )['c'];
                            Db::exec('DELETE FROM ip_overrides_v6 WHERE ip BETWEEN :s AND :e', ['s' => $s6, 'e' => $e6]);
                        } else {
                            $s = (int)$row['start_addr']; $e = (int)$row['end_addr'];
                            $cascaded = (int) Db::row(
                                'SELECT COUNT(*) AS c FROM ip_overrides WHERE ip BETWEEN :s AND :e',
                                ['s' => $s, 'e' => $e]
                            )['c'];
                            Db::exec('DELETE FROM ip_overrides WHERE ip BETWEEN :s AND :e', ['s' => $s, 'e' => $e]);
                        }
                        $cascadeTotal += $cascaded;
                        Db::exec('DELETE FROM subnets WHERE id = :id', ['id' => (int)$row['id']]);
                        AuditLog::record(
                            'bulk.subnet.delete.row', 'subnet',
                            self::rowCidr($row),
                            "Bulk delete" . ($cascaded > 0 ? " (cascaded $cascaded IP record" . ($cascaded === 1 ? '' : 's') . ')' : ''),
                            $me,
                            self::auditRow($row),
                            ['cascaded' => $cascaded, 'batch_uuid' => $batch]
                        );
                    }
                });
                AuditLog::record(
                    'bulk.subnet.delete', 'bulk', $batch,
                    "Bulk delete: $count $noun" . ($cascadeTotal > 0 ? ", $cascadeTotal IP record(s) cascaded" : ''),
                    $me,
                    null,
                    ['count' => $count, 'cascaded_total' => $cascadeTotal, 'subnet_ids' => array_map(static fn ($r) => (int)$r['id'], $rows)]
                );
                self::bulkResponse(['kind' => 'ok', 'msg' => "Deleted $count $noun" . ($cascadeTotal > 0 ? " and $cascadeTotal cascaded IP record(s)" : '') . '.']);
                return;
            }

            default:
                self::bulkResponse(['kind' => 'error', 'msg' => 'Unknown bulk action.']);
                return;
        }
    }

    /** @param array{kind:string,msg:string} $banner */
    private static function bulkResponse(array $banner): void
    {
        // After a bulk action, re-render the table with current filters so the
        // user sees the updated rows. Include an inline banner above the table.
        $params = self::filterParams();
        $result = self::queryList($params);
        View::fragment('subnets/_bulk_response', [
            'banner' => $banner,
            'params' => $params,
            'result' => $result,
        ]);
    }

    // ---- split / join --------------------------------------------------

    /** @param array<string,string> $params */
    public static function splitForm(array $params): void
    {
        Auth::requireLogin();
        $id  = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        $parentPrefix = (int) $row['prefix'];
        $maxPrefix     = self::splitMaxPrefix($row);
        $defaultTarget = min($maxPrefix, $parentPrefix + 1);
        $targetPrefix = (int) ($_GET['target_prefix'] ?? $defaultTarget);
        if ($targetPrefix <= $parentPrefix || $targetPrefix > $maxPrefix) {
            $targetPrefix = $defaultTarget;
        }

        $parentCidr = self::rowCidr($row);
        $preview = self::splitPreview($row, $targetPrefix);
        $blocker = self::nestedBlocker($row);

        View::render('subnets/split', [
            'title'        => 'Split ' . $parentCidr,
            'subnet'       => $row,
            'parent_cidr'  => $parentCidr,
            'parent_prefix'=> $parentPrefix,
            'max_prefix'   => $maxPrefix,
            'target_prefix'=> $targetPrefix,
            'preview'      => $preview,
            'blocker'      => $blocker,
            'errors'       => [],
        ]);
    }

    /** @param array<string,string> $params */
    public static function splitPreviewFragment(array $params): void
    {
        Auth::requireLogin();
        $id  = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        $parentPrefix = (int) $row['prefix'];
        $maxPrefix     = self::splitMaxPrefix($row);
        $defaultTarget = min($maxPrefix, $parentPrefix + 1);
        $targetPrefix = (int) ($_GET['target_prefix'] ?? $defaultTarget);
        if ($targetPrefix <= $parentPrefix || $targetPrefix > $maxPrefix) {
            $targetPrefix = $defaultTarget;
        }

        View::fragment('subnets/_split_preview', [
            'subnet'        => $row,
            'parent_cidr'   => self::rowCidr($row),
            'target_prefix' => $targetPrefix,
            'preview'       => self::splitPreview($row, $targetPrefix),
        ]);
    }

    /** @param array<string,string> $params */
    public static function split(array $params): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $id  = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        $parentPrefix = (int) $row['prefix'];
        $maxPrefix    = self::splitMaxPrefix($row);
        $targetPrefix = (int) ($_POST['target_prefix'] ?? 0);
        $parentCidr   = self::rowCidr($row);
        $isV6         = self::isV6($row);

        if ($targetPrefix <= $parentPrefix || $targetPrefix > $maxPrefix) {
            http_response_code(422);
            View::render('subnets/split', [
                'title'        => 'Split ' . $parentCidr,
                'subnet'       => $row,
                'parent_cidr'  => $parentCidr,
                'parent_prefix'=> $parentPrefix,
                'max_prefix'   => $maxPrefix,
                'target_prefix'=> max($parentPrefix + 1, min($maxPrefix, $targetPrefix)),
                'preview'      => self::splitPreview($row, min($maxPrefix, $parentPrefix + 1)),
                'blocker'      => null,
                'errors'       => ['target_prefix' => 'Target prefix must be ' . ($parentPrefix + 1) . '..' . $maxPrefix . '.'],
            ]);
            return;
        }

        $blocker = self::nestedBlocker($row);
        if ($blocker !== null) {
            http_response_code(409);
            View::render('subnets/split', [
                'title'        => 'Split ' . $parentCidr,
                'subnet'       => $row,
                'parent_cidr'  => $parentCidr,
                'parent_prefix'=> $parentPrefix,
                'max_prefix'   => $maxPrefix,
                'target_prefix'=> $targetPrefix,
                'preview'      => self::splitPreview($row, $targetPrefix),
                'blocker'      => $blocker,
                'errors'       => ['_nested' => 'Cannot split: nested subnet '
                    . self::rowCidr($blocker)
                    . ' (id #' . (int)$blocker['id'] . ') sits inside this block. Remove or join it first.'],
            ]);
            return;
        }

        $childCount = 1 << ($targetPrefix - $parentPrefix);
        $now = Db::now();
        $me  = Auth::currentId();

        $children = [];
        Db::transaction(function () use ($row, $isV6, $childCount, $targetPrefix, $now, $me, &$children, $id): void {
            if ($isV6) {
                $cur  = (string) $row['start_v6'];
                $step = IpMath6::blockSizeBin($targetPrefix);
                for ($i = 0; $i < $childCount; $i++) {
                    $ce = IpMath6::endAddrBin($cur, $targetPrefix);
                    Db::exec(
                        'INSERT INTO subnets
                            (family, prefix, start_addr, end_addr, start_v6, end_v6,
                             description, status, assignment, notes,
                             created_at, modified_at, modified_by)
                         VALUES ("v6", :p, 0, 0, :s6, :e6, :d, "available", "", :n, :t, :t, :me)',
                        ['p' => $targetPrefix, 's6' => $cur, 'e6' => $ce,
                         'd' => $row['description'], 'n' => $row['notes'], 't' => $now, 'me' => $me]
                    );
                    $children[] = [
                        'id'   => (int) Db::pdo()->lastInsertId(),
                        'cidr' => IpMath6::formatCidr($cur, $targetPrefix),
                    ];
                    $cur = IpMath6::addBin($cur, $step);
                }
            } else {
                $start     = (int) $row['start_addr'];
                $childSize = IpMath::blockSize($targetPrefix);
                // A flagged parent's pending PTR cleanup must survive the split — the
                // parent row is deleted below, so each child inherits the queue flag
                // (together the children cover exactly the parent's range).
                $pcn = (int)($row['ptr_clear_needed'] ?? 0) === 1 ? 1 : 0;
                for ($i = 0; $i < $childCount; $i++) {
                    $cs = $start + $i * $childSize;
                    $ce = $cs + $childSize - 1;
                    Db::exec(
                        'INSERT INTO subnets
                            (family, prefix, start_addr, end_addr,
                             description, status, assignment, notes,
                             created_at, modified_at, modified_by, ptr_clear_needed)
                         VALUES ("v4", :p, :s, :e, :d, "available", "", :n, :t, :t, :me, :pcn)',
                        ['p' => $targetPrefix, 's' => $cs, 'e' => $ce,
                         'd' => $row['description'], 'n' => $row['notes'], 't' => $now, 'me' => $me,
                         'pcn' => $pcn]
                    );
                    $children[] = [
                        'id'   => (int) Db::pdo()->lastInsertId(),
                        'cidr' => IpMath::formatCidr($cs, $targetPrefix),
                    ];
                }
            }
            Db::exec('DELETE FROM subnets WHERE id = :id', ['id' => $id]);
        });

        AuditLog::record(
            'subnet.split', 'subnet', $parentCidr,
            sprintf('Split %s into %d × /%d', $parentCidr, $childCount, $targetPrefix),
            $me,
            self::auditRow($row),
            ['children' => $children, 'count' => $childCount, 'child_prefix' => $targetPrefix]
        );

        self::flash('ok', sprintf('Split %s into %d × /%d.', $parentCidr, $childCount, $targetPrefix));
        header('Location: /subnets?q=' . urlencode($parentCidr), true, 302);
    }

    /** @param array<string,string> $params */
    public static function joinForm(array $params): void
    {
        Auth::requireLogin();
        $id  = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        $info = self::joinInfo($row);

        View::render('subnets/join', [
            'title'      => 'Join ' . self::rowCidr($row),
            'subnet'     => $row,
            'info'       => $info,
        ]);
    }

    /** @param array<string,string> $params */
    public static function join(array $params): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $id  = (int) ($params['id'] ?? 0);
        $row = self::loadOr404($id);
        if ($row === null) return;

        // Inline join: the subnet list posts here via htmx and swaps the refreshed
        // table back into #results, so there's no separate confirmation page.
        $isHx = ($_SERVER['HTTP_HX_REQUEST'] ?? '') === 'true';

        $info = self::joinInfo($row);
        if (!$info['can_join']) {
            if ($isHx) {
                self::bulkResponse(['kind' => 'error', 'msg' => (string) $info['reason']]);
                return;
            }
            http_response_code(409);
            View::render('subnets/join', ['title' => 'Cannot join', 'subnet' => $row, 'info' => $info]);
            return;
        }

        $a = $row;
        $b = $info['sibling_row'];
        $isV6 = self::isV6($a);
        $parentPrefix = $info['parent_prefix'];
        $parentStart  = $info['parent_start'];
        $parentEnd    = $info['parent_end'];
        $parentStartBin = $info['parent_start_bin'];
        $parentEndBin   = $info['parent_end_bin'];
        $now = Db::now();
        $me  = Auth::currentId();

        // Parent metadata: same-description if children agree, else "merged: …".
        $description = ((string)$a['description'] === (string)$b['description'])
            ? (string)$a['description']
            : trim(mb_substr('merged: ' . $a['description'] . ' / ' . $b['description'], 0, self::DESC_MAX));
        $notes = (string)($a['notes'] ?? '');
        if (((string)($b['notes'] ?? '')) !== '') {
            $notes = $notes === '' ? (string)$b['notes'] : ($notes . "\n---\n" . (string)$b['notes']);
        }

        // Carry any pending PTR cleanup over to the parent: the child rows are deleted
        // below, which would otherwise silently drop their queue entries before the
        // hourly drain runs. v4-gated — the drain only processes family='v4', so a
        // flagged v6 row would sit in the queue forever.
        $pcn = !$isV6
            && ((int)($a['ptr_clear_needed'] ?? 0) === 1 || (int)($b['ptr_clear_needed'] ?? 0) === 1)
            ? 1 : 0;

        $parentId = null;
        Db::transaction(function () use (
            $a, $b, $isV6, $parentPrefix, $parentStart, $parentEnd, $parentStartBin, $parentEndBin,
            $description, $notes, $now, $me, $pcn, &$parentId
        ): void {
            Db::exec(
                'INSERT INTO subnets
                    (family, prefix, start_addr, end_addr, start_v6, end_v6,
                     description, status, assignment, notes,
                     created_at, modified_at, modified_by, ptr_clear_needed)
                 VALUES (:f, :p, :s, :e, :s6, :e6, :d, "available", "", :n, :t, :t, :me, :pcn)',
                [
                    'f' => $a['family'], 'p' => $parentPrefix,
                    's' => $isV6 ? 0 : $parentStart, 'e' => $isV6 ? 0 : $parentEnd,
                    's6' => $isV6 ? $parentStartBin : null, 'e6' => $isV6 ? $parentEndBin : null,
                    'd' => $description, 'n' => $notes !== '' ? $notes : null,
                    't' => $now, 'me' => $me, 'pcn' => $pcn,
                ]
            );
            $parentId = (int) Db::pdo()->lastInsertId();
            Db::exec('DELETE FROM subnets WHERE id IN (:a, :b)', ['a' => (int)$a['id'], 'b' => (int)$b['id']]);
        });

        $aCidr = self::rowCidr($a);
        $bCidr = self::rowCidr($b);
        $parentCidr = $info['parent_cidr'];

        AuditLog::record(
            'subnet.join', 'subnet', $parentCidr,
            sprintf('Joined %s + %s → %s', $aCidr, $bCidr, $parentCidr),
            $me,
            ['a' => self::auditRow($a), 'b' => self::auditRow($b)],
            ['id' => $parentId, 'cidr' => $parentCidr]
        );

        $msg = sprintf('Joined %s + %s → %s.', $aCidr, $bCidr, $parentCidr);
        if ($isHx) {
            self::bulkResponse(['kind' => 'ok', 'msg' => $msg]);
            return;
        }

        self::flash('ok', $msg);
        header('Location: /subnets/' . (int)$parentId, true, 302);
    }

    /**
     * @param array<string,mixed> $row
     * @return array{count:int,first_few:list<array{cidr:string,start:int,end:int}>,truncated:bool,total_addresses:int}
     */
    private static function splitPreview(array $row, int $targetPrefix): array
    {
        $parentPrefix = (int) $row['prefix'];
        $cap = 8;

        if (self::isV6($row)) {
            // Fan-out is capped via splitMaxPrefix(), so (target - parent) is small
            // enough that 2^delta is a safe PHP int.
            $childCount = 1 << ($targetPrefix - $parentPrefix);
            $firstFew = [];
            $cur  = (string) $row['start_v6'];
            $step = IpMath6::blockSizeBin($targetPrefix);
            for ($i = 0; $i < min($cap, $childCount); $i++) {
                $firstFew[] = [
                    'cidr'  => IpMath6::formatCidr($cur, $targetPrefix),
                    'start' => 0,
                    'end'   => 0,
                ];
                $cur = IpMath6::addBin($cur, $step);
            }
            return [
                'count'           => $childCount,
                'first_few'       => $firstFew,
                'truncated'       => $childCount > $cap,
                'total_addresses' => 0,
                'addr_each'       => IpMath6::addressCountLabel($targetPrefix),
            ];
        }

        $start = (int) $row['start_addr'];
        $childSize  = IpMath::blockSize($targetPrefix);
        $childCount = IpMath::blockSize($parentPrefix) / $childSize;
        $firstFew = [];
        for ($i = 0; $i < min($cap, $childCount); $i++) {
            $cs = $start + $i * $childSize;
            $ce = $cs + $childSize - 1;
            $firstFew[] = [
                'cidr'  => IpMath::formatCidr($cs, $targetPrefix),
                'start' => $cs,
                'end'   => $ce,
            ];
        }
        return [
            'count'           => (int) $childCount,
            'first_few'       => $firstFew,
            'truncated'       => $childCount > $cap,
            'total_addresses' => $childSize,
            'addr_each'       => number_format($childSize),
        ];
    }

    /** @param array<string,mixed> $row @return array<string,mixed>|null */
    private static function nestedBlocker(array $row): ?array
    {
        $id = (int) $row['id'];
        if (self::isV6($row)) {
            return Db::row(
                'SELECT id, family, start_v6, end_v6, prefix, description
                 FROM subnets
                 WHERE family = "v6" AND start_v6 >= :s AND end_v6 <= :e AND id != :id
                 ORDER BY prefix DESC LIMIT 1',
                ['s' => (string)$row['start_v6'], 'e' => (string)$row['end_v6'], 'id' => $id]
            );
        }
        return Db::row(
            'SELECT id, family, start_addr, end_addr, prefix, description
             FROM subnets
             WHERE family = "v4" AND start_addr >= :s AND end_addr <= :e AND id != :id
             ORDER BY prefix DESC LIMIT 1',
            ['s' => (int)$row['start_addr'], 'e' => (int)$row['end_addr'], 'id' => $id]
        );
    }

    /**
     * Highest child prefix offered when splitting $row. For v6 the fan-out is
     * capped (2^(target-parent) children) so a single split can't try to insert
     * billions of rows — MAX_SPLIT_DELTA_V6 bounds it to 2^10 = 1024 children.
     *
     * @param array<string,mixed> $row
     */
    private static function splitMaxPrefix(array $row): int
    {
        $parent = (int) $row['prefix'];
        return self::isV6($row)
            ? min(IpMath6::BITS, $parent + self::MAX_SPLIT_DELTA_V6)
            : 32;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{can_join:bool, reason:?string, sibling_cidr:?string, sibling_row:?array<string,mixed>, parent_prefix:int, parent_start:int, parent_end:int, parent_cidr:?string}
     */
    private static function joinInfo(array $row): array
    {
        $prefix = (int) $row['prefix'];
        // Common "no join" shape; specific branches override the populated keys.
        $none = [
            'can_join' => false, 'reason' => null,
            'sibling_cidr' => null, 'sibling_row' => null,
            'parent_prefix' => 0, 'parent_start' => 0, 'parent_end' => 0,
            'parent_start_bin' => null, 'parent_end_bin' => null, 'parent_cidr' => null,
        ];
        if ($prefix === 0) {
            return ['reason' => 'A /0 has no parent.'] + $none;
        }

        if (self::isV6($row)) {
            $sib = IpMath6::siblingBin((string) $row['start_v6'], $prefix);
            $sibCidr = IpMath6::formatCidr($sib['start_bin'], $sib['prefix']);
            $sibRow = Db::row(
                'SELECT * FROM subnets WHERE family = "v6" AND start_v6 = :s AND prefix = :p',
                ['s' => $sib['start_bin'], 'p' => $sib['prefix']]
            );
            $parentPrefix = $prefix - 1;
            $parentCidr   = IpMath6::formatCidr($sib['parent_start_bin'], $parentPrefix);
            $base = [
                'sibling_cidr' => $sibCidr,
                'parent_prefix' => $parentPrefix, 'parent_start' => 0, 'parent_end' => 0,
                'parent_start_bin' => $sib['parent_start_bin'], 'parent_end_bin' => $sib['parent_end_bin'],
                'parent_cidr' => $parentCidr,
            ];
            if ($sibRow === null) {
                return ['can_join' => false, 'sibling_row' => null,
                    'reason' => "Sibling $sibCidr is not a managed subnet — create it first, or split a covering /$parentPrefix."]
                    + $base;
            }
            return ['can_join' => true, 'reason' => null, 'sibling_row' => $sibRow] + $base;
        }

        $start = (int) $row['start_addr'];
        $sib = IpMath::sibling($start, $prefix);
        if ($sib === null) {
            return ['reason' => 'No aligned sibling exists.'] + $none;
        }
        $sibCidr = IpMath::formatCidr($sib['start'], $sib['prefix']);
        $sibRow = Db::row(
            'SELECT * FROM subnets WHERE family = "v4" AND start_addr = :s AND prefix = :p',
            ['s' => $sib['start'], 'p' => $sib['prefix']]
        );
        $parentPrefix = $prefix - 1;
        $parentStart  = $sib['parent_start'];
        $parentEnd    = $sib['parent_end'];
        $parentCidr   = IpMath::formatCidr($parentStart, $parentPrefix);
        $base = [
            'sibling_cidr' => $sibCidr,
            'parent_prefix' => $parentPrefix, 'parent_start' => $parentStart, 'parent_end' => $parentEnd,
            'parent_start_bin' => null, 'parent_end_bin' => null,
            'parent_cidr' => $parentCidr,
        ];
        if ($sibRow === null) {
            return ['can_join' => false, 'sibling_row' => null,
                'reason' => "Sibling $sibCidr is not a managed subnet — create it first, or split a covering /$parentPrefix."]
                + $base;
        }
        return ['can_join' => true, 'reason' => null, 'sibling_row' => $sibRow] + $base;
    }

    // ---- list query ----------------------------------------------------

    /**
     * Normalize GET params for the list page / fragment.
     * Returns a struct with everything the views and SQL builder need.
     *
     * @return array{q:string,q_subnet:string,q_desc:string,size:string,prefix:?int,prefix_op:string,status:string,sort:string,page:int,q_kind:string,q_ip:?int,q_cidr:?array{family:string,prefix:int,start:int,end:int}}
     */
    private static function filterParams(): array
    {
        $q         = trim((string) ($_GET['q'] ?? ''));

        // Dedicated size filter box: "/24" exact, ">/24" larger subnets, "</24"
        // smaller (and ">=" / "<=" inclusive); the slash is optional. A bigger block
        // = smaller prefix number, so ">" maps to a "<" comparison on the prefix.
        $sizeRaw  = trim((string) ($_GET['size'] ?? ''));
        $prefix   = null;
        $prefixOp = 'eq';
        if ($sizeRaw !== '' && preg_match('#^(>=|<=|>|<)?/?(\d{1,3})$#', $sizeRaw, $sm) && (int)$sm[2] <= 128) {
            $prefix   = (int)$sm[2];
            $prefixOp = ['' => 'eq', '>' => 'lt', '>=' => 'le', '<' => 'gt', '<=' => 'ge'][$sm[1]];
        }

        $status    = (string) ($_GET['status'] ?? 'any');
        if (!in_array($status, ['any', 'mergeable', ...self::STATUSES], true)) $status = 'any';
        $sort      = (string) ($_GET['sort'] ?? 'cidr');
        $page      = max(1, (int) ($_GET['page'] ?? 1));

        // Combined search: "<subnet-fragment> <description…>". Only when the text
        // before the first space looks like part of a subnet (digits / dots / slash,
        // with at least one digit) do we split it — the first token matches the
        // subnet (CIDR/IP), everything after the space matches the description.
        // Otherwise the whole string is treated as one query (the existing behavior).
        $qSubnet = $q;
        $qDesc   = '';
        if ($q !== '' && ($sp = strpos($q, ' ')) !== false) {
            $first = substr($q, 0, $sp);
            $rest  = trim(substr($q, $sp + 1));
            if ($rest !== '' && preg_match('#^[0-9./]+$#', $first) && preg_match('#[0-9]#', $first)) {
                $qSubnet = $first;
                $qDesc   = $rest;
            }
        }

        // Dispatch the subnet portion (whole query when no description split).
        // A CIDR or bare address of either family becomes a containment/overlap
        // lookup; anything else falls back to substring text search.
        $qKind  = 'none';
        $qIp    = null;
        $qIpBin = null;
        $qCidr  = null;
        $qCidrLabel = '';
        if ($qSubnet !== '') {
            if (str_contains($qSubnet, '/')) {
                $c = IpMath::parseCidrAny($qSubnet);
                if ($c !== null) {
                    $qKind = 'cidr';
                    $qCidr = $c;
                    $qCidrLabel = self::cidrLabel($c);
                } else {
                    $qKind = 'text';
                }
            } elseif (filter_var($qSubnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $qKind = 'ip';
                $qIp = IpMath::ipToInt($qSubnet);
            } elseif (($bin = IpMath6::ipToBin($qSubnet)) !== null) {
                $qKind  = 'ip';
                $qIpBin = $bin;
            } else {
                $qKind = 'text';
            }
        }

        return [
            'q'            => $q,
            'q_subnet'     => $qSubnet,
            'q_desc'       => $qDesc,
            'size'         => $sizeRaw,
            'prefix'       => $prefix,
            'prefix_op'    => $prefixOp,
            'status'       => $status,
            'sort'         => $sort,
            'page'         => $page,
            'q_kind'       => $qKind,
            'q_ip'         => $qIp,
            'q_ip_bin'     => $qIpBin,
            'q_cidr'       => $qCidr,
            'q_cidr_label' => $qCidrLabel,
        ];
    }

    /**
     * SQL that renders an IPv4 row's CIDR as the same text the UI shows
     * (e.g. "199.87.228.0/24"), so a plain LIKE can match partial input.
     */
    private const V4_CIDR_SQL =
        "(((start_addr>>24)&255)||'.'||((start_addr>>16)&255)||'.'"
        . "||((start_addr>>8)&255)||'.'||(start_addr&255)||'/'||prefix)";

    private const SORT_COLUMNS = [
        // user-facing key => SQL ORDER BY clause for ASC and DESC.
        // v6 rows share start_addr = 0, so start_v6 is the address tiebreaker that
        // orders them among themselves (NULL for v4 rows, which sort by start_addr).
        'cidr'        => ['start_addr ASC, start_v6 ASC, prefix ASC',  'start_addr DESC, start_v6 DESC, prefix DESC'],
        'size'        => ['prefix DESC',                 'prefix ASC'],   // asc = smallest blocks; desc = biggest blocks
        'description' => ['description ASC, start_addr ASC', 'description DESC, start_addr ASC'],
        'status'      => ['status ASC, start_addr ASC',  'status DESC, start_addr ASC'],
        'modified'    => ['modified_at ASC',             'modified_at DESC'],
    ];

    /**
     * Build the WHERE clause + binds for the current filter params. Shared by the
     * paginated list and the "copy all matching CIDRs" export so both apply the
     * exact same search/size/status filtering.
     *
     * @param array<string,mixed> $p filterParams()
     * @return array{0:string,1:array<string,mixed>}
     */
    private static function buildFilter(array $p): array
    {
        $where = ['1=1'];
        $binds = [];

        // Per-admin "show IPv6" preference: when off, the main-page list, search,
        // usage aggregate and copy-export all restrict to v4. (Direct /subnets/{id}
        // access to a v6 row is unaffected — this only scopes the listing.)
        if (!Auth::showIpv6()) {
            $where[] = "family = 'v4'";
        }

        // Builds the subnet-match clause for $p['q_subnet']: substring match against
        // the rendered CIDR text, plus IP-containment / CIDR-overlap when the query
        // is a full IP or slash-CIDR. Reused by both single and combined search.
        $subnetMatch = static function (array $p, array &$binds): string {
            $or = ["(family = 'v4' AND " . self::V4_CIDR_SQL . ' LIKE :ql)'];
            $binds['ql'] = '%' . $p['q_subnet'] . '%';
            if ($p['q_kind'] === 'ip') {
                $or[] = 'family = "v4" AND start_addr <= :qip AND end_addr >= :qip';
                $binds['qip'] = $p['q_ip'];
            } elseif ($p['q_kind'] === 'cidr') {
                $or[] = 'family = :qf AND start_addr <= :qe AND end_addr >= :qs';
                $binds['qf'] = $p['q_cidr']['family'];
                $binds['qs'] = $p['q_cidr']['start'];
                $binds['qe'] = $p['q_cidr']['end'];
            }
            return '(' . implode(' OR ', $or) . ')';
        };

        if ($p['q_desc'] !== '') {
            // Combined search: subnet fragment AND description both must match.
            $where[] = $subnetMatch($p, $binds);
            $where[] = 'description LIKE :qd';
            $binds['qd'] = '%' . $p['q_desc'] . '%';
        } elseif ($p['q'] !== '') {
            // Single query: plain substring match against the visible value
            // (description, assignment, and the rendered CIDR text) — so "199.8" or
            // "199.87.228.6" find any subnet whose text contains it. For a full IP or
            // a slash-CIDR we additionally OR in containment / overlap, so "find the
            // subnet holding this address" still works too.
            $or = [
                'description LIKE :ql',
                'assignment LIKE :ql',
                "(family = 'v4' AND " . self::V4_CIDR_SQL . ' LIKE :ql)',
            ];
            $binds['ql'] = '%' . $p['q'] . '%';

            // v6 has no in-SQL CIDR rendering, so v6 subnets aren't matched by the
            // partial CIDR-text LIKE above; they're found by exact containment/overlap
            // when the query parses as a v6 address or CIDR (plus description/assignment).
            if ($p['q_kind'] === 'ip') {
                if ($p['q_ip_bin'] !== null) {
                    $or[] = 'family = "v6" AND start_v6 <= :qip6 AND end_v6 >= :qip6';
                    $binds['qip6'] = $p['q_ip_bin'];
                } else {
                    $or[] = 'family = "v4" AND start_addr <= :qip AND end_addr >= :qip';
                    $binds['qip'] = $p['q_ip'];
                }
            } elseif ($p['q_kind'] === 'cidr') {
                if (($p['q_cidr']['family'] ?? 'v4') === 'v6') {
                    $or[] = 'family = "v6" AND start_v6 <= :qe6 AND end_v6 >= :qs6';
                    $binds['qs6'] = $p['q_cidr']['start_bin'];
                    $binds['qe6'] = $p['q_cidr']['end_bin'];
                } else {
                    $or[] = 'family = "v4" AND start_addr <= :qe AND end_addr >= :qs';
                    $binds['qs'] = $p['q_cidr']['start'];
                    $binds['qe'] = $p['q_cidr']['end'];
                }
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }

        if ($p['prefix'] !== null) {
            $op = ['eq' => '=', 'le' => '<=', 'ge' => '>=', 'lt' => '<', 'gt' => '>'][$p['prefix_op']] ?? '=';
            $where[] = "prefix $op :pp";
            $binds['pp'] = $p['prefix'];
        }

        if ($p['status'] === 'mergeable') {
            // "Can be merged": a v4 subnet whose description says "free" AND whose
            // aligned sibling (the other half of the /(prefix-1)) also exists and is
            // "free" — i.e. the green-circle pairs. SQLite has no XOR, so the sibling
            // start flips the (32-prefix) bit with a CASE add/subtract.
            $freeMatch = static fn (string $c): string =>
                "($c LIKE 'free' OR $c LIKE 'free %' OR $c LIKE '% free' OR $c LIKE '% free %')";
            $blk = '(1 << (32 - subnets.prefix))';
            $sibStart = "subnets.start_addr + (CASE WHEN (subnets.start_addr & $blk) = 0 THEN $blk ELSE -$blk END)";
            $where[] = "subnets.family = 'v4' AND subnets.prefix > 0 AND "
                . $freeMatch('subnets.description')
                . " AND EXISTS (SELECT 1 FROM subnets s2"
                . " WHERE s2.family = subnets.family AND s2.prefix = subnets.prefix"
                . " AND s2.start_addr = $sibStart AND " . $freeMatch('s2.description') . ')';
        } elseif ($p['status'] !== 'any') {
            $where[] = 'status = :pstatus';
            $binds['pstatus'] = $p['status'];
        }

        return [implode(' AND ', $where), $binds];
    }

    /** Resolve a sort key (with optional leading "-" for DESC) to an ORDER BY clause. */
    private static function orderClause(string $sort): string
    {
        $dir = 0;
        if (str_starts_with($sort, '-')) { $dir = 1; $sort = substr($sort, 1); }
        if (!isset(self::SORT_COLUMNS[$sort])) { $sort = 'cidr'; $dir = 0; }
        return self::SORT_COLUMNS[$sort][$dir];
    }

    /**
     * Export the selected subnets as plain text — one CIDR per line, sorted by
     * address. Backs the "Copy CIDRs" bulk-bar button, which posts the checked row
     * ids (which persist across pages) and writes the response to the clipboard.
     */
    public static function copySelected(): void
    {
        Auth::requireLogin();

        $idsIn = $_POST['ids'] ?? [];
        if (!is_array($idsIn)) $idsIn = [];
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $idsIn),
            static fn ($v) => $v > 0
        )));

        header('Content-Type: text/plain; charset=utf-8');
        if ($ids === []) return;

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Db::all(
            "SELECT family, prefix, start_addr, start_v6 FROM subnets
             WHERE id IN ($placeholders)
             ORDER BY start_addr ASC, start_v6 ASC, prefix ASC",
            $ids
        );

        $out = '';
        foreach ($rows as $r) {
            $out .= self::rowCidr($r) . "\n";
        }
        echo $out;
    }

    /**
     * @param array<string,mixed> $p filterParams()
     * @return array{rows:list<array<string,mixed>>, page:int, per_page:int, total:int, total_pages:int, highlight_ids:list<int>, sort:string}
     */
    private static function queryList(array $p): array
    {
        [$whereSql, $binds] = self::buildFilter($p);
        $orderBy = self::orderClause($p['sort']);

        $total = (int) Db::row("SELECT COUNT(*) AS c FROM subnets WHERE $whereSql", $binds)['c'];

        // IP-usage aggregate over the WHOLE filtered set (not just this page).
        // total = sum of v4 block sizes; used = same but only non-"available" subnets.
        $agg = Db::row(
            "SELECT
                COALESCE(SUM(CASE WHEN family='v4' THEN (1 << (32 - prefix)) ELSE 0 END), 0) AS total_ips,
                COALESCE(SUM(CASE WHEN family='v4' AND status <> 'available' THEN (1 << (32 - prefix)) ELSE 0 END), 0) AS used_ips
             FROM subnets WHERE $whereSql",
            $binds
        );
        $stats = ['total_ips' => (int) $agg['total_ips'], 'used_ips' => (int) $agg['used_ips']];

        $perPage = self::PER_PAGE;
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($p['page'], $totalPages);
        $offset = ($page - 1) * $perPage;

        $rows = Db::all(
            "SELECT id, family, prefix, start_addr, end_addr, start_v6, end_v6,
                    description, status, assignment, modified_at
             FROM subnets
             WHERE $whereSql
             ORDER BY $orderBy
             LIMIT :lim OFFSET :off",
            $binds + ['lim' => $perPage, 'off' => $offset]
        );

        // For single-IP search, highlight the longest-prefix-match (most specific row).
        $highlight = [];
        if ($p['q_kind'] === 'ip') {
            $best = $p['q_ip_bin'] !== null
                ? Db::row(
                    'SELECT id FROM subnets WHERE family = "v6"
                     AND start_v6 <= :qip AND end_v6 >= :qip
                     ORDER BY prefix DESC LIMIT 1',
                    ['qip' => $p['q_ip_bin']]
                )
                : Db::row(
                    'SELECT id FROM subnets WHERE family = "v4"
                     AND start_addr <= :qip AND end_addr >= :qip
                     ORDER BY prefix DESC LIMIT 1',
                    ['qip' => $p['q_ip']]
                );
            if ($best !== null) $highlight[] = (int) $best['id'];
        }

        // Any active search/filter renders a flat list — the supernet tree grouping
        // is only useful for browsing the full, unfiltered set. So we group only when
        // nothing has been entered (no text search, size filter, or status filter).
        $hasFilter = $p['q'] !== '' || $p['prefix'] !== null || $p['status'] !== 'any';
        $flat = $hasFilter;

        // v4 and v6 occupy disjoint address spaces, so build their buckets separately:
        // v4 keeps the supernet tree grouping; v6 renders as flat singleton rows (a
        // first cut — a v6 block can't meaningfully nest under a v4 /20 cap).
        $v4rows = array_values(array_filter($rows, static fn ($r) => (string) $r['family'] !== 'v6'));
        $v6rows = array_values(array_filter($rows, static fn ($r) => (string) $r['family'] === 'v6'));
        $v4buckets = $flat ? self::flatBuckets($v4rows) : self::groupByBucket($v4rows);
        $buckets = array_merge($v4buckets, self::v6Buckets($v6rows));

        return [
            'rows'          => $rows,
            'buckets'       => $buckets,
            'page'          => $page,
            'per_page'      => $perPage,
            'total'         => $total,
            'total_pages'   => $totalPages,
            'highlight_ids' => $highlight,
            'joinable_ids'  => self::joinableIds($rows),
            'stats'         => $stats,
            'sort'          => $p['sort'],
        ];
    }

    /**
     * Of the given page rows, which subnet ids can be joined — i.e. their aligned
     * sibling (the other half of the enclosing /(prefix-1)) also exists as a managed
     * subnet. Grouped by (family, prefix) so it costs one query per distinct prefix
     * rather than one per row, and it checks the whole table since the sibling may
     * sit on another page. Mirrors joinInfo()'s can_join test.
     *
     * For each joinable id we also return the partner it would merge with (its id +
     * CIDR) and the resulting parent CIDR, so the UI can name and highlight the pair.
     *
     * @param list<array<string,mixed>> $rows
     * is_lower marks the lower-address half of the pair (start == parent start), so
     * the view can point its arrow toward the partner: the lower half sits above its
     * sibling in address order and points down, the upper half points up.
     *
     * both_free is true when BOTH this subnet's and its partner's descriptions
     * contain the word "free" — the view tints those circles green.
     *
     * @return array<int,array{partner_id:int,partner_cidr:string,parent_cidr:string,is_lower:bool,both_free:bool}>
     */
    private static function joinableIds(array $rows): array
    {
        if (!$rows) return [];

        $groups = []; // "family|prefix" => ['fam','prefix','want'=>[sibStart => [['id','start','desc'],..]]]
        foreach ($rows as $r) {
            $prefix = (int) $r['prefix'];
            if ($prefix <= 0 || (string) $r['family'] !== 'v4') continue;
            $start = (int) $r['start_addr'];
            $sib   = $start ^ (1 << (32 - $prefix));
            $key   = $r['family'] . '|' . $prefix;
            $groups[$key]['fam']    = (string) $r['family'];
            $groups[$key]['prefix'] = $prefix;
            $groups[$key]['want'][$sib][] = [
                'id'    => (int) $r['id'],
                'start' => $start,
                'desc'  => (string) $r['description'],
            ];
        }

        $hasFree = static fn (string $s): bool => preg_match('/\bfree\b/i', $s) === 1;

        $joinable = [];
        foreach ($groups as $g) {
            $prefix    = $g['prefix'];
            $sibStarts = array_keys($g['want']);
            $ph        = implode(',', array_fill(0, count($sibStarts), '?'));
            $found = Db::all(
                "SELECT id, start_addr, description FROM subnets WHERE family = ? AND prefix = ? AND start_addr IN ($ph)",
                array_merge([$g['fam'], $prefix], $sibStarts)
            );
            $sibByStart = [];
            foreach ($found as $f) {
                $sibByStart[(int) $f['start_addr']] = [
                    'id'   => (int) $f['id'],
                    'desc' => (string) $f['description'],
                ];
            }

            foreach ($g['want'] as $sibStart => $wanters) {
                if (!isset($sibByStart[$sibStart])) continue;
                $partner     = $sibByStart[$sibStart];
                $partnerCidr = IpMath::formatCidr($sibStart, $prefix);
                $partnerFree = $hasFree($partner['desc']);
                foreach ($wanters as $w) {
                    $parentStart = $w['start'] & IpMath::netmask($prefix - 1);
                    $joinable[$w['id']] = [
                        'partner_id'   => $partner['id'],
                        'partner_cidr' => $partnerCidr,
                        'parent_cidr'  => IpMath::formatCidr($parentStart, $prefix - 1),
                        'is_lower'     => ($w['start'] === $parentStart),
                        'both_free'    => $partnerFree && $hasFree($w['desc']),
                    ];
                }
            }
        }

        // v6 join detection: one sibling lookup per v6 row (v6 row counts are small,
        // and BLOB-keyed batching buys little). Mirrors the v4 partner/parent shape.
        foreach ($rows as $r) {
            if ((string) $r['family'] !== 'v6') continue;
            $prefix = (int) $r['prefix'];
            if ($prefix <= 0) continue;
            $sib = IpMath6::siblingBin((string) $r['start_v6'], $prefix);
            $partner = Db::row(
                'SELECT id, description FROM subnets WHERE family = "v6" AND start_v6 = :s AND prefix = :p',
                ['s' => $sib['start_bin'], 'p' => $prefix]
            );
            if ($partner === null) continue;
            $startBin = (string) $r['start_v6'];
            $joinable[(int) $r['id']] = [
                'partner_id'   => (int) $partner['id'],
                'partner_cidr' => IpMath6::formatCidr($sib['start_bin'], $prefix),
                'parent_cidr'  => IpMath6::formatCidr($sib['parent_start_bin'], $prefix - 1),
                'is_lower'     => ($startBin === $sib['parent_start_bin']),
                'both_free'    => $hasFree((string) $partner['description']) && $hasFree((string) $r['description']),
            ];
        }
        return $joinable;
    }

    /**
     * v6 rows as flat singleton buckets (see queryList: v6 doesn't share the v4 tree
     * grouping). Mirrors flatBuckets but formats the CIDR via IpMath6.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private static function v6Buckets(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $cidr = self::rowCidr($r);
            $out[] = [
                'cidr'      => $cidr,
                'slug'      => str_replace([':', '.', '/'], '-', $cidr),
                'start'     => 0,
                'prefix'    => (int) $r['prefix'],
                'count'     => 1,
                'by_status' => ['available' => 0, 'assigned' => 0, 'reserved' => 0],
                'ip_total'    => 0,
                'ip_assigned' => 0,
                'rows'      => [$r],
                'singleton' => true,
            ];
        }
        return $out;
    }

    /**
     * Render rows as a flat list — one singleton bucket per row, so the tree view
     * shows no supernet group headers. Used for search/filter results.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{cidr:string,slug:string,start:int,prefix:int,count:int,by_status:array{available:int,assigned:int,reserved:int},ip_total:int,ip_assigned:int,rows:list<array<string,mixed>>,singleton:bool}>
     */
    private static function flatBuckets(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $cidr = long2ip((int) $r['start_addr']) . '/' . (int) $r['prefix'];
            $out[] = [
                'cidr'      => $cidr,
                'slug'      => str_replace(['.', '/'], '-', $cidr),
                'start'     => (int) $r['start_addr'],
                'prefix'    => (int) $r['prefix'],
                'count'     => 1,
                'by_status' => ['available' => 0, 'assigned' => 0, 'reserved' => 0],
                'ip_total'    => 0,
                'ip_assigned' => 0,
                'rows'      => [$r],
                'singleton' => true,
            ];
        }
        return $out;
    }

    /**
     * Group rows into tree buckets.
     *
     * Two-phase:
     *   1. Cluster rows by their enclosing /20 (the cap — "/20 is the largest possible nest").
     *   2. Within each cluster, recurse (see emitBuckets): a block earns a container
     *      header only when its rows completely TILE the smallest aligned supernet
     *      covering them (no gaps). So a handful of /27s + /28s + /29s that fill one /24
     *      get a /24 header — but two stray /24s with an empty /24 between them are NOT
     *      glued under a synthetic /21; the gap-free sub-block keeps its own header and
     *      the rest fall through as singletons.
     *
     * Rows with no enclosing tiled block are marked `singleton=true` so the view can
     * render them at top level without a redundant "bucket header above its only child"
     * pair.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{cidr:string,slug:string,start:int,prefix:int,count:int,by_status:array{available:int,assigned:int,reserved:int},ip_total:int,ip_assigned:int,rows:list<array<string,mixed>>,singleton:bool}>
     */
    private static function groupByBucket(array $rows): array
    {
        if (!$rows) return [];

        // Phase 1: cluster by enclosing /20.
        $cap = 20;
        $clusters = [];
        foreach ($rows as $row) {
            $s = (int) $row['start_addr'];
            $mask = (~((1 << (32 - $cap)) - 1)) & 0xFFFFFFFF;
            $key  = $s & $mask;
            $clusters[$key][] = $row;
        }

        // Phase 2: within each cluster, emit buckets recursively. A bucket only earns a
        // container heading when its rows completely tile it (no gaps); ranges with gaps
        // are split so a synthetic supernet is never invented over empty space.
        $buckets = [];
        foreach ($clusters as $group) {
            foreach (self::emitBuckets($group) as $b) {
                $buckets[] = $b;
            }
        }
        // Order by address so headings and loose (singleton) rows stay interleaved where
        // they belong — e.g. a lone 184.105.218.0/24 sits just above the 184.105.220.0/23
        // group. The exception: loose fragments SMALLER than a /24 (prefix > 24) are minor
        // leftovers, so they sink to the bottom rather than cluttering the address order.
        // Within each band, sort by address; on a start tie the shorter prefix (enclosing
        // block) sorts first.
        $sinks = static fn (array $x): bool => $x['singleton'] && (int) $x['prefix'] > 24;
        usort($buckets, static function ($a, $b) use ($sinks) {
            $as = $sinks($a);
            $bs = $sinks($b);
            if ($as !== $bs) {
                return $as <=> $bs;
            }
            return [$a['start'], $a['prefix']] <=> [$b['start'], $b['prefix']];
        });
        return $buckets;
    }

    /**
     * Recursively split a set of rows into display buckets. A bucket earns a container
     * heading only when its rows fully TILE the smallest aligned supernet covering them
     * (no gaps) — import/join forbid overlaps, so sum(sizes) === supernet size proves it.
     * Otherwise the supernet is halved and each half recursed, so only genuinely gap-free
     * sub-blocks get a heading and the rest fall through as singleton (header-less) rows.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{cidr:string,slug:string,start:int,prefix:int,count:int,by_status:array{available:int,assigned:int,reserved:int},ip_total:int,ip_assigned:int,rows:list<array<string,mixed>>,singleton:bool}>
     */
    private static function emitBuckets(array $rows): array
    {
        if (!$rows) return [];
        if (count($rows) === 1) {
            $r = $rows[0];
            return [self::makeBucket((int) $r['start_addr'], (int) $r['prefix'], $rows, true)];
        }

        $minStart = PHP_INT_MAX;
        $maxEnd   = 0;
        $sizeSum  = 0;
        foreach ($rows as $r) {
            $s = (int) $r['start_addr'];
            $e = (int) $r['end_addr'];
            if ($s < $minStart) $minStart = $s;
            if ($e > $maxEnd)   $maxEnd   = $e;
            $sizeSum += $e - $s + 1;
        }
        [$bStart, $bPrefix] = self::minAlignedSupernet($minStart, $maxEnd);
        $supSize = 1 << (32 - $bPrefix);

        // Gap-free: the rows tile the supernet exactly → one real container heading.
        if ($sizeSum === $supSize) {
            return [self::makeBucket($bStart, $bPrefix, $rows, false)];
        }

        // Has a gap: split the supernet in half and recurse. minAlignedSupernet picks the
        // prefix where min and max first disagree, so rows straddle the midpoint and both
        // halves are non-empty — each recursion strictly shrinks the span.
        $mid   = $bStart + intdiv($supSize, 2);
        $lower = [];
        $upper = [];
        foreach ($rows as $r) {
            if ((int) $r['start_addr'] < $mid) $lower[] = $r;
            else                               $upper[] = $r;
        }
        return array_merge(self::emitBuckets($lower), self::emitBuckets($upper));
    }

    /**
     * Build a bucket descriptor with the status / IP-usage aggregates the view consumes.
     *
     * @param list<array<string,mixed>> $rows
     * @return array{cidr:string,slug:string,start:int,prefix:int,count:int,by_status:array{available:int,assigned:int,reserved:int},ip_total:int,ip_assigned:int,rows:list<array<string,mixed>>,singleton:bool}
     */
    private static function makeBucket(int $start, int $prefix, array $rows, bool $singleton): array
    {
        $byStatus   = ['available' => 0, 'assigned' => 0, 'reserved' => 0];
        $ipTotal    = 0;
        $ipAssigned = 0;
        foreach ($rows as $r) {
            $st = (string) $r['status'];
            if (isset($byStatus[$st])) $byStatus[$st]++;
            $size = (int) $r['end_addr'] - (int) $r['start_addr'] + 1;
            $ipTotal += $size;
            if ($st === 'assigned') $ipAssigned += $size;
        }
        $cidr = long2ip($start) . '/' . $prefix;
        return [
            'cidr'        => $cidr,
            'slug'        => str_replace(['.', '/'], '-', $cidr),
            'start'       => $start,
            'prefix'      => $prefix,
            'count'       => count($rows),
            'by_status'   => $byStatus,
            'ip_total'    => $ipTotal,
            'ip_assigned' => $ipAssigned,
            'rows'        => $rows,
            'singleton'   => $singleton,
        ];
    }

    /**
     * Smallest aligned IPv4 supernet [start, prefix] that fully contains [minStart, maxEnd].
     *
     * @return array{0:int,1:int}
     */
    private static function minAlignedSupernet(int $minStart, int $maxEnd): array
    {
        if ($minStart === $maxEnd) {
            return [$minStart, 32];
        }
        $xor = ($minStart ^ $maxEnd) & 0xFFFFFFFF;
        // Highest set bit in $xor → that's the deepest bit position where min and max disagree.
        $highBit = 0;
        for ($i = 31; $i >= 0; $i--) {
            if (($xor >> $i) & 1) { $highBit = $i; break; }
        }
        $prefix = 32 - ($highBit + 1);
        $mask   = $prefix === 0 ? 0 : ((~((1 << (32 - $prefix)) - 1)) & 0xFFFFFFFF);
        return [$minStart & $mask, $prefix];
    }

    // ---- helpers --------------------------------------------------------

    /** @return array<string,mixed>|null */
    private static function loadOr404(int $id): ?array
    {
        if ($id <= 0) { self::notFound(); return null; }
        $row = Db::row('SELECT * FROM subnets WHERE id = :id', ['id' => $id]);
        if ($row === null) { self::notFound(); return null; }
        return $row;
    }

    /**
     * True when a status edit frees the subnet — i.e. it transitions from a non-available
     * status (assigned/reserved) to 'available'. This is the single point that decides
     * whether to enqueue PTR cleanup (ptr_clear_needed = 1); drained by bin/dns-ptr-cleanup.php.
     * Creation/import/merge/split/join intentionally do not call this (they make brand-new
     * available rows). If we later want restructuring to enqueue too, this is the one hook.
     * Note: while restructuring never ENQUEUES, join/merge/split do PRESERVE an already-set
     * flag onto their replacement rows (v4 only) — otherwise the INSERT+DELETE would
     * silently drop queued cleanup before the hourly drain runs.
     */
    private static function freedToAvailable(string $old, string $new): bool
    {
        return $new === 'available' && $old !== 'available';
    }

    private static function notFound(): void
    {
        http_response_code(404);
        View::render('placeholder', ['title' => 'Not found', 'message' => 'No such subnet.']);
    }

    /** @return array<string,string> */
    private static function readInput(): array
    {
        return [
            'cidr'        => trim((string) ($_POST['cidr'] ?? '')),
            'description' => trim((string) ($_POST['description'] ?? '')),
            'status'      => (string) ($_POST['status'] ?? 'available'),
            'assignment'  => trim((string) ($_POST['assignment'] ?? '')),
            'notes'       => rtrim((string) ($_POST['notes'] ?? '')),
        ];
    }

    /** @return array<string,string> */
    private static function defaultInput(): array
    {
        return ['cidr' => '', 'description' => '', 'status' => 'available', 'assignment' => '', 'notes' => ''];
    }

    /**
     * @param array<string,string> $input
     * @return array<string,string>
     */
    private static function validate(array $input): array
    {
        $errors = [];
        if (IpMath::parseCidrAny($input['cidr']) === null) {
            $errors['cidr'] = 'Enter a valid, aligned IPv4 or IPv6 CIDR, e.g. 10.0.0.0/24 or 2001:db8::/48.';
        }
        if (mb_strlen($input['description']) > self::DESC_MAX) {
            $errors['description'] = 'Description must be ≤ ' . self::DESC_MAX . ' characters.';
        }
        if (!in_array($input['status'], self::STATUSES, true)) {
            $errors['status'] = 'Invalid status.';
        }
        if (mb_strlen($input['assignment']) > self::ASSIGN_MAX) {
            $errors['assignment'] = 'Assignment must be ≤ ' . self::ASSIGN_MAX . ' characters.';
        }
        if (mb_strlen($input['notes']) > self::NOTES_MAX) {
            $errors['notes'] = 'Notes must be ≤ ' . self::NOTES_MAX . ' characters.';
        }
        return $errors;
    }

    private static function flash(string $kind, string $msg): void
    {
        Session::start();
        $_SESSION['_flash'] = ['kind' => $kind, 'msg' => $msg];
    }

    /** @return array{kind:string,msg:string}|null */
    private static function popFlash(): ?array
    {
        Session::start();
        $f = $_SESSION['_flash'] ?? null;
        unset($_SESSION['_flash']);
        return is_array($f) ? $f : null;
    }

    // ---- family helpers ------------------------------------------------

    /** @param array<string,mixed> $row */
    private static function isV6(array $row): bool
    {
        return (string) ($row['family'] ?? 'v4') === 'v6';
    }

    /** Largest valid prefix for a family (the single-address /N). */
    private static function maxPrefix(string $family): int
    {
        return $family === 'v6' ? IpMath6::BITS : 32;
    }

    /** Format a parseCidrAny() result as "addr/N" regardless of family. */
    private static function cidrLabel(array $cidr): string
    {
        return ($cidr['family'] ?? 'v4') === 'v6'
            ? IpMath6::formatCidr($cidr['start_bin'], $cidr['prefix'])
            : IpMath::formatCidr($cidr['start'], $cidr['prefix']);
    }

    /** Format a subnets-table row's CIDR for either family. */
    private static function rowCidr(array $row): string
    {
        return self::isV6($row)
            ? IpMath6::formatCidr((string) $row['start_v6'], (int) $row['prefix'])
            : IpMath::formatCidr((int) $row['start_addr'], (int) $row['prefix']);
    }

    /**
     * Make a subnets row safe for the JSON audit log: v6 rows carry raw 16-byte
     * BLOBs in start_v6/end_v6 which json_encode() would choke on (invalid UTF-8),
     * so replace them with a readable 'cidr' string.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function auditRow(array $row): array
    {
        if (!self::isV6($row)) {
            return $row;
        }
        $cidr = self::rowCidr($row);
        unset($row['start_v6'], $row['end_v6'], $row['start_addr'], $row['end_addr']);
        $row['cidr'] = $cidr;
        return $row;
    }
}
