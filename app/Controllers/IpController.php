<?php
declare(strict_types=1);

namespace App\Controllers;

use App\AuditLog;
use App\Auth;
use App\Controllers\SubnetController;
use App\Db;
use App\IpMath;
use App\IpMath6;
use App\Session;
use App\View;

final class IpController
{
    private const STATUSES   = ['available', 'assigned', 'reserved'];
    private const ASSIGN_MAX  = 255;
    private const NOTES_MAX   = 10000;

    /** @param array<string,string> $params */
    public static function editForm(array $params): void
    {
        Auth::requireLogin();
        $ctx = self::resolveOr404($params);
        if ($ctx === null) return;

        $existing = self::loadExisting($ctx);
        $input = [
            'status'     => $existing['status']     ?? 'available',
            'assignment' => $existing['assignment'] ?? '',
            'notes'      => $existing['notes']      ?? '',
        ];

        View::render('ips/edit', [
            'title'       => 'Edit ' . $ctx['display'],
            'ip'          => $ctx['key'],
            'ip_string'   => $ctx['display'],
            'subnet'      => $ctx['subnet'],
            'subnet_cidr' => self::subnetCidr($ctx['subnet']),
            'back_url'    => self::backUrl($ctx),
            'existing'    => $existing,
            'input'       => $input,
            'errors'      => [],
        ]);
    }

    /** @param array<string,string> $params */
    public static function update(array $params): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $ctx = self::resolveOr404($params);
        if ($ctx === null) return;

        $input = [
            'status'     => (string) ($_POST['status']     ?? 'available'),
            'assignment' => trim((string) ($_POST['assignment'] ?? '')),
            'notes'      => rtrim((string) ($_POST['notes']      ?? '')),
        ];
        $errors = [];
        if (!in_array($input['status'], self::STATUSES, true)) {
            $errors['status'] = 'Invalid status.';
        }
        if (mb_strlen($input['assignment']) > self::ASSIGN_MAX) {
            $errors['assignment'] = 'Assignment must be ≤ ' . self::ASSIGN_MAX . ' characters.';
        }
        if (mb_strlen($input['notes']) > self::NOTES_MAX) {
            $errors['notes'] = 'Notes must be ≤ ' . self::NOTES_MAX . ' characters.';
        }

        $existing = self::loadExisting($ctx);

        if ($errors !== []) {
            http_response_code(422);
            View::render('ips/edit', [
                'title'       => 'Edit ' . $ctx['display'],
                'ip'          => $ctx['key'],
                'ip_string'   => $ctx['display'],
                'subnet'      => $ctx['subnet'],
                'subnet_cidr' => self::subnetCidr($ctx['subnet']),
                'back_url'    => self::backUrl($ctx),
                'existing'    => $existing,
                'input'       => $input,
                'errors'      => $errors,
            ]);
            return;
        }

        $now   = Db::now();
        $me    = Auth::currentId();
        $notes = $input['notes'] === '' ? null : $input['notes'];
        $table = $ctx['table'];

        if ($existing === null) {
            Db::exec(
                "INSERT INTO $table
                    (ip, status, assignment, notes, created_at, modified_at, modified_by)
                 VALUES (:ip, :s, :a, :n, :t, :t, :me)",
                ['ip' => $ctx['key'], 's' => $input['status'], 'a' => $input['assignment'], 'n' => $notes,
                 't' => $now, 'me' => $me]
            );
            $action = 'ip.create';
            $summary = 'Created override for ' . $ctx['display'];
        } else {
            Db::exec(
                "UPDATE $table SET
                    status = :s, assignment = :a, notes = :n,
                    modified_at = :t, modified_by = :me
                 WHERE ip = :ip",
                ['ip' => $ctx['key'], 's' => $input['status'], 'a' => $input['assignment'], 'n' => $notes,
                 't' => $now, 'me' => $me]
            );
            $action = 'ip.update';
            $summary = 'Updated ' . $ctx['display'];
        }

        AuditLog::record(
            $action, 'ip',
            $ctx['display'],
            $summary, $me,
            self::auditBefore($ctx, $existing),
            ['status' => $input['status'], 'assignment' => $input['assignment'], 'notes' => $input['notes']]
        );

        Session::start();
        $_SESSION['_flash'] = ['kind' => 'ok', 'msg' => 'Saved ' . $ctx['display'] . '.'];
        header('Location: ' . self::backUrl($ctx), true, 302);
    }

    /** @param array<string,string> $params */
    public static function delete(array $params): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $ctx = self::resolveOr404($params);
        if ($ctx === null) return;

        $existing = self::loadExisting($ctx);
        if ($existing !== null) {
            Db::exec("DELETE FROM {$ctx['table']} WHERE ip = :ip", ['ip' => $ctx['key']]);
            AuditLog::record(
                'ip.reset', 'ip',
                $ctx['display'],
                'Reset ' . $ctx['display'] . ' to default',
                Auth::currentId(),
                self::auditBefore($ctx, $existing), null
            );
            Session::start();
            $_SESSION['_flash'] = ['kind' => 'ok', 'msg' => 'Reset ' . $ctx['display'] . ' to default.'];
        }
        header('Location: ' . self::backUrl($ctx), true, 302);
    }

    // ---- helpers --------------------------------------------------------

    /**
     * Parse the {ip} route param (either family) and find the enclosing managed
     * subnet. 404s if either fails. Returns a context struct that abstracts over
     * the family-specific override table and primary key.
     *
     * @param array<string,string> $params
     * @return array{family:string,key:int|string,display:string,subnet:array<string,mixed>,table:string}|null
     */
    private static function resolveOr404(array $params): ?array
    {
        // Decode in case a v6 address arrived percent-encoded (colons → %3A).
        $ipStr = rawurldecode((string) ($params['ip'] ?? ''));

        $v4 = IpMath::ipToInt($ipStr);
        if ($v4 !== null) {
            $subnet = Db::row(
                'SELECT * FROM subnets
                 WHERE family = "v4" AND start_addr <= :ip AND end_addr >= :ip
                 ORDER BY prefix DESC LIMIT 1',
                ['ip' => $v4]
            );
            if ($subnet === null) {
                self::notFound(IpMath::intToIp($v4) . ' is not inside any managed subnet.');
                return null;
            }
            return [
                'family'  => 'v4',
                'key'     => $v4,
                'display' => IpMath::intToIp($v4),
                'subnet'  => $subnet,
                'table'   => 'ip_overrides',
            ];
        }

        $v6 = IpMath6::ipToBin($ipStr);
        if ($v6 !== null) {
            $subnet = Db::row(
                'SELECT * FROM subnets
                 WHERE family = "v6" AND start_v6 <= :ip AND end_v6 >= :ip
                 ORDER BY prefix DESC LIMIT 1',
                ['ip' => $v6]
            );
            if ($subnet === null) {
                self::notFound(IpMath6::binToIp($v6) . ' is not inside any managed subnet.');
                return null;
            }
            return [
                'family'  => 'v6',
                'key'     => $v6,
                'display' => IpMath6::binToIp($v6),
                'subnet'  => $subnet,
                'table'   => 'ip_overrides_v6',
            ];
        }

        self::notFound("'$ipStr' is not a valid IP address.");
        return null;
    }

    /**
     * @param array{table:string,key:int|string} $ctx
     * @return array<string,mixed>|null
     */
    private static function loadExisting(array $ctx): ?array
    {
        return Db::row("SELECT * FROM {$ctx['table']} WHERE ip = :ip", ['ip' => $ctx['key']]);
    }

    /**
     * The v6 override row carries a raw 16-byte BLOB in `ip`, which json_encode()
     * can't serialize — replace it with the readable address for the audit log.
     *
     * @param array{family:string,display:string} $ctx
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>|null
     */
    private static function auditBefore(array $ctx, ?array $existing): ?array
    {
        if ($existing === null || $ctx['family'] !== 'v6') {
            return $existing;
        }
        $existing['ip'] = $ctx['display'];
        return $existing;
    }

    /** @param array<string,mixed> $subnet */
    private static function subnetCidr(array $subnet): string
    {
        return (string) ($subnet['family'] ?? 'v4') === 'v6'
            ? IpMath6::formatCidr((string) $subnet['start_v6'], (int) $subnet['prefix'])
            : IpMath::formatCidr((int) $subnet['start_addr'], (int) $subnet['prefix']);
    }

    private static function notFound(string $msg): void
    {
        http_response_code(404);
        View::render('placeholder', ['title' => 'Not found', 'message' => $msg]);
    }

    /** @param array{family:string,key:int|string,subnet:array<string,mixed>} $ctx */
    private static function backUrl(array $ctx): string
    {
        $id = (int) $ctx['subnet']['id'];
        if ($ctx['family'] === 'v6') {
            // No per-IP listing for v6 — just return to the subnet page.
            return '/subnets/' . $id;
        }
        $start = (int) $ctx['subnet']['start_addr'];
        $page  = (int) floor(((int)$ctx['key'] - $start) / SubnetController::IP_PAGE_SIZE) + 1;
        return '/subnets/' . $id . '?page=' . $page;
    }
}
