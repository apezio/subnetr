<?php
declare(strict_types=1);

namespace App\Controllers\Api;

use App\ApiToken;
use App\AuditLog;
use App\Db;
use App\IpMath;

/**
 * JSON API for external consumers (e.g. WHMCS). Bearer-token authenticated —
 * deliberately NOT using Auth::requireLogin()/Session::requireCsrf(), which are
 * for the cookie/browser flow. Subnets are keyed by CIDR (query string / body),
 * not by id, because callers know the CIDR, not Subnetr's internal row id.
 */
final class SubnetApiController
{
    private const DESC_MAX = 100; // matches SubnetController::DESC_MAX

    /**
     * GET /api/subnets?cidr=10.0.0.0/24   — exact block lookup, or
     * GET /api/subnets?addr=10.0.0.0      — prefix-agnostic lookup by network address.
     * Existence check + description read. Any active token may read.
     */
    public static function show(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (ApiToken::authenticate() === null) {
            self::fail(401, 'Unauthorized');
            return;
        }

        $cidrParam = trim((string) ($_GET['cidr'] ?? ''));
        $addrParam = trim((string) ($_GET['addr'] ?? ''));

        if ($cidrParam !== '') {
            self::showByCidr($cidrParam);
            return;
        }
        if ($addrParam !== '') {
            self::showByAddr($addrParam);
            return;
        }
        self::fail(422, 'Provide a cidr or addr parameter.');
    }

    /** Exact CIDR lookup: a single subnet or 404. */
    private static function showByCidr(string $cidrParam): void
    {
        $cidr = IpMath::parseCidr($cidrParam);
        if ($cidr === null) {
            self::fail(422, 'Invalid or unaligned CIDR.');
            return;
        }

        $row = self::findSubnet($cidr);
        if ($row === null) {
            self::fail(404, 'No such subnet.');
            return;
        }

        echo json_encode(self::present($row), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Prefix-agnostic lookup by network address. Returns every subnet whose
     * network address equals $addrParam (a base address may be shared by
     * several prefixes, e.g. 10.1.1.0/24 and 10.1.1.0/26). Always 200 with a
     * `matches` list (possibly empty), ordered most-specific first.
     */
    private static function showByAddr(string $addrParam): void
    {
        $addr = IpMath::ipToInt($addrParam);
        if ($addr === null) {
            self::fail(422, 'Invalid IPv4 address.');
            return;
        }

        $rows = Db::all(
            'SELECT id, start_addr, prefix, status, description
               FROM subnets
              WHERE family = :f AND start_addr = :s
              ORDER BY prefix DESC',
            ['f' => 'v4', 's' => $addr]
        );

        echo json_encode([
            'addr'    => IpMath::intToIp($addr),
            'matches' => array_map([self::class, 'present'], $rows),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Shape a subnet row for the API.
     *
     * @param array<string,mixed> $row
     * @return array{cidr:string,status:mixed,description:mixed}
     */
    private static function present(array $row): array
    {
        return [
            'cidr'        => IpMath::formatCidr((int) $row['start_addr'], (int) $row['prefix']),
            'status'      => $row['status'],
            'description' => $row['description'],
        ];
    }

    /**
     * POST /api/subnets/description  (body: cidr, description)
     * Update-only: a missing CIDR is a 404, never an upsert. Requires can_write.
     */
    public static function updateDescription(): void
    {
        header('Content-Type: application/json; charset=utf-8');

        $token = ApiToken::authenticate();
        if ($token === null) {
            self::fail(401, 'Unauthorized');
            return;
        }
        if ($token['can_write'] !== 1) {
            self::fail(403, 'Token is read-only.');
            return;
        }

        $cidr = IpMath::parseCidr((string) ($_POST['cidr'] ?? ''));
        if ($cidr === null) {
            self::fail(422, 'Invalid or unaligned CIDR.');
            return;
        }

        $row = self::findSubnet($cidr);
        if ($row === null) {
            self::fail(404, 'No such subnet.');
            return;
        }

        $desc = trim((string) ($_POST['description'] ?? ''));
        if (mb_strlen($desc) > self::DESC_MAX) {
            self::fail(422, 'Description must be ≤ ' . self::DESC_MAX . ' characters.');
            return;
        }

        $label = IpMath::formatCidr((int) $row['start_addr'], (int) $row['prefix']);

        if ($desc === (string) $row['description']) {
            echo json_encode(['cidr' => $label, 'description' => $desc], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            return;
        }

        $me = $token['admin_id'];
        Db::exec(
            'UPDATE subnets SET description = :d, modified_at = :t, modified_by = :me WHERE id = :id',
            ['d' => $desc, 't' => Db::now(), 'me' => $me, 'id' => (int) $row['id']]
        );
        AuditLog::record(
            'subnet.description', 'subnet',
            $label,
            'API: set description', $me,
            ['description' => $row['description']],
            ['description' => $desc]
        );

        echo json_encode(['cidr' => $label, 'description' => $desc], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Look up a subnet by parsed CIDR parts.
     *
     * @param array{family:string,prefix:int,start:int,end:int} $cidr
     * @return array<string,mixed>|null
     */
    private static function findSubnet(array $cidr): ?array
    {
        return Db::row(
            'SELECT id, start_addr, prefix, status, description
               FROM subnets
              WHERE family = :f AND start_addr = :s AND prefix = :p',
            ['f' => $cidr['family'], 's' => $cidr['start'], 'p' => $cidr['prefix']]
        );
    }

    private static function fail(int $code, string $message): void
    {
        http_response_code($code);
        echo json_encode(['error' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
