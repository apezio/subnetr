<?php
declare(strict_types=1);

namespace App;

/**
 * Live reverse-DNS (PTR) lookup for the subnet IP view.
 *
 * Given a uint32 IP range (one page of the IP list, ≤256 addresses), returns a
 * map of IP-int → PTR text by fetching whole reverse zones from PowerDNS. Because
 * reverse zones are /24, a 256-IP page maps to a single zone (two only when the
 * page straddles a /24 boundary), so we make ONE HTTP request per zone — never
 * one request per address.
 *
 * Everything is best-effort: a missing config/powerdns.php, an unreachable server,
 * or a non-existent zone yields an empty (or partial) map rather than an error, so
 * viewing a subnet never fails because of DNS. Reuses {@see PowerDns} (HTTP client)
 * and {@see ReverseDns} (PTR-name math); App\Config doesn't know powerdns.php, so we
 * load it directly the same way bin/dns-ptr-cleanup.php does.
 */
final class PtrLookup
{
    private const SUFFIX = '.in-addr.arpa.';

    /**
     * @return array<int,string> IP-int → PTR text (joined with ", " when an
     *                           address has multiple PTR records). Absent IPs
     *                           simply aren't keyed.
     */
    public static function forRange(int $start, int $end): array
    {
        if ($end < $start) {
            return [];
        }
        $pdns = self::client();
        if ($pdns === null) {
            return [];
        }

        $map = [];
        foreach (self::zonesForRange($start, $end) as $zone) {
            try {
                $rrsets = $pdns->getZoneRrsets($zone);
            } catch (\Throwable $e) {
                continue;                                    // zone missing / API error — skip it
            }
            foreach ($rrsets as $rr) {
                if (($rr['type'] ?? '') !== 'PTR') {
                    continue;
                }
                $ip = ReverseDns::ptrNameToInt((string) ($rr['name'] ?? ''));
                if ($ip === null || $ip < $start || $ip > $end) {
                    continue;
                }
                $values = [];
                foreach ((array) ($rr['records'] ?? []) as $rec) {
                    if (!empty($rec['disabled'])) {
                        continue;
                    }
                    $content = trim((string) ($rec['content'] ?? ''));
                    if ($content !== '') {
                        $values[] = $content;
                    }
                }
                if ($values !== []) {
                    $map[$ip] = implode(', ', $values);
                }
            }
        }
        return $map;
    }

    /**
     * The distinct /24 reverse-zone ids overlapping [start, end]. A PowerDNS zone
     * id is the canonical name with a trailing dot, e.g. "0.0.10.in-addr.arpa.".
     *
     * @return list<string>
     */
    private static function zonesForRange(int $start, int $end): array
    {
        $zones = [];
        $first = $start >> 8;                                // /24 network index
        $last  = $end >> 8;
        for ($net = $first; $net <= $last; $net++) {
            $octets = explode('.', IpMath::intToIp($net << 8));   // e.g. ['10','0','0','0']
            $zones[] = $octets[2] . '.' . $octets[1] . '.' . $octets[0] . self::SUFFIX;
        }
        return $zones;
    }

    /** Build a PowerDns client from config/powerdns.php, or null if unavailable. */
    private static function client(): ?PowerDns
    {
        $path = APP_ROOT . '/config/powerdns.php';
        if (!is_file($path)) {
            return null;
        }
        try {
            $cfg = require $path;
            return is_array($cfg) ? new PowerDns($cfg) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
