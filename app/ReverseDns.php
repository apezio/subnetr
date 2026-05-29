<?php
declare(strict_types=1);

namespace App;

/**
 * Pure IPv4 reverse-DNS (in-addr.arpa) math. No I/O, no globals — unit-testable.
 *
 * Builds on {@see IpMath} for uint32 <-> dotted conversion. Handles only standard
 * classful reverse zones (/8, /16, /24); classless RFC 2317 delegations and IPv6
 * (ip6.arpa) names return null so callers can log and skip them rather than guess.
 */
final class ReverseDns
{
    private const SUFFIX = '.in-addr.arpa';

    /** PTR owner name for an IPv4 address, fully qualified: 10.0.0.42 → "42.0.0.10.in-addr.arpa." */
    public static function ptrName(int $ip): string
    {
        $octets = explode('.', IpMath::intToIp($ip));        // ['10','0','0','42']
        return implode('.', array_reverse($octets)) . self::SUFFIX . '.';
    }

    /**
     * Inverse of {@see ptrName}: decode a PTR owner name back to a uint32.
     * Returns null for anything that isn't a standard 4-octet v4 host PTR
     * (e.g. zone apexes, ip6.arpa, RFC 2317 "0/25.…" names, garbage).
     */
    public static function ptrNameToInt(string $name): ?int
    {
        $labels = self::labelsBeforeSuffix($name);
        if ($labels === null || count($labels) !== 4) {
            return null;
        }
        return self::octetsToInt(array_reverse($labels), 4);
    }

    /**
     * The [startInt, endInt] uint32 range a standard reverse zone covers, or null if the
     * zone name isn't a plain /8, /16, or /24 in-addr.arpa zone.
     *   "10.in-addr.arpa."      → /8   192? no — 10.0.0.0 .. 10.255.255.255
     *   "168.192.in-addr.arpa." → /16  192.168.0.0 .. 192.168.255.255
     *   "5.168.192.in-addr.arpa." → /24 192.168.5.0 .. 192.168.5.255
     *
     * @return array{0:int,1:int}|null
     */
    public static function zoneNameToRange(string $zone): ?array
    {
        $labels = self::labelsBeforeSuffix($zone);
        if ($labels === null) {
            return null;
        }
        $k = count($labels);
        if ($k < 1 || $k > 3) {
            return null;                                     // 0 = apex, 4 = single host, neither is a zone we drain
        }
        // Leading octets of the network are the labels reversed; pad the rest with zeros.
        $start = self::octetsToInt(array_reverse($labels), $k);
        if ($start === null) {
            return null;
        }
        $prefix = $k * 8;
        return [$start, IpMath::endAddr($start, $prefix)];
    }

    /**
     * Split a name into its labels before the ".in-addr.arpa" suffix (trailing dot
     * optional, case-insensitive). Returns null if the suffix is absent or the prefix
     * is empty. Does not validate that labels are numeric — callers do that.
     *
     * @return list<string>|null
     */
    private static function labelsBeforeSuffix(string $name): ?array
    {
        $n = strtolower(rtrim(trim($name), '.'));
        if (!str_ends_with($n, self::SUFFIX)) {
            return null;
        }
        $head = substr($n, 0, -strlen(self::SUFFIX));
        $head = rtrim($head, '.');
        if ($head === '') {
            return null;                                     // bare "in-addr.arpa" apex
        }
        return explode('.', $head);
    }

    /**
     * Turn an ordered octet list (most-significant first) into a uint32, left-aligned
     * so a partial list (e.g. 2 octets for a /16) fills the high bytes. Validates each
     * label is an integer 0..255; returns null otherwise.
     *
     * @param list<string> $octets
     */
    private static function octetsToInt(array $octets, int $count): ?int
    {
        $n = 0;
        for ($i = 0; $i < 4; $i++) {
            $v = 0;
            if ($i < $count) {
                $label = $octets[$i] ?? '';
                if (!ctype_digit($label)) {
                    return null;
                }
                $v = (int) $label;
                if ($v > 255) {
                    return null;
                }
            }
            $n = ($n << 8) | $v;
        }
        return $n;
    }
}
