<?php
declare(strict_types=1);

namespace App;

/**
 * Pure IPv4 subnet math. No I/O, no globals — safe to unit-test in isolation.
 * All addresses are uint32 stored as PHP int (which is 64-bit signed on this host).
 */
final class IpMath
{
    public const V4_MAX = 4294967295;       // 2^32 - 1

    public static function ipToInt(string $ip): ?int
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }
        $n = ip2long($ip);
        if ($n === false) {
            return null;
        }
        // ip2long returns a signed int on 32-bit builds; on 64-bit it's already 0..2^32-1
        return $n < 0 ? $n + 4294967296 : $n;
    }

    public static function intToIp(int $n): string
    {
        if ($n < 0 || $n > self::V4_MAX) {
            throw new \InvalidArgumentException("uint32 out of range: $n");
        }
        return long2ip($n);
    }

    /** Netmask as uint32. /0 → 0, /32 → 0xFFFFFFFF. */
    public static function netmask(int $prefix): int
    {
        self::assertPrefix($prefix);
        if ($prefix === 0)  return 0;
        if ($prefix === 32) return self::V4_MAX;
        return self::V4_MAX & ~((1 << (32 - $prefix)) - 1) & self::V4_MAX;
    }

    public static function wildcard(int $prefix): int
    {
        return self::V4_MAX ^ self::netmask($prefix);
    }

    /** Number of addresses in a /prefix block (1 .. 2^32). */
    public static function blockSize(int $prefix): int
    {
        self::assertPrefix($prefix);
        return 1 << (32 - $prefix);
    }

    /**
     * Parse "a.b.c.d/N" into normalized parts. Returns null on any error,
     * including unaligned input (e.g. "10.0.0.5/24").
     *
     * @return array{family:string,prefix:int,start:int,end:int}|null
     */
    public static function parseCidr(string $s): ?array
    {
        $s = trim($s);
        if ($s === '' || !str_contains($s, '/')) {
            return null;
        }
        [$ip, $p] = explode('/', $s, 2);
        if (!ctype_digit($p)) return null;
        $prefix = (int) $p;
        if ($prefix < 0 || $prefix > 32) return null;

        $start = self::ipToInt($ip);
        if ($start === null) return null;

        $mask = self::netmask($prefix);
        if (($start & $mask) !== $start) {
            return null; // unaligned
        }

        $end = self::endAddr($start, $prefix);
        return ['family' => 'v4', 'prefix' => $prefix, 'start' => $start, 'end' => $end];
    }

    /**
     * Parse a CIDR of either family, trying IPv4 first then IPv6. The returned
     * struct always carries a 'family' key; v4 results have int 'start'/'end',
     * v6 results have binary 'start_bin'/'end_bin' (see {@see IpMath6::parseCidr}).
     *
     * @return array{family:string,prefix:int,start?:int,end?:int,start_bin?:string,end_bin?:string}|null
     */
    public static function parseCidrAny(string $s): ?array
    {
        $v4 = self::parseCidr($s);
        if ($v4 !== null) {
            return $v4;
        }
        return IpMath6::parseCidr($s);
    }

    public static function endAddr(int $start, int $prefix): int
    {
        self::assertPrefix($prefix);
        return $start + self::blockSize($prefix) - 1;
    }

    public static function formatCidr(int $start, int $prefix): string
    {
        return self::intToIp($start) . '/' . $prefix;
    }

    public static function containsIp(int $start, int $end, int $ip): bool
    {
        return $ip >= $start && $ip <= $end;
    }

    public static function overlaps(int $s1, int $e1, int $s2, int $e2): bool
    {
        return $s1 <= $e2 && $e1 >= $s2;
    }

    /**
     * For a /p subnet, the sibling /p that would join with it into a /(p-1) parent.
     * Returns null if no sibling exists (p == 0).
     *
     * @return array{prefix:int,start:int,end:int,parent_start:int,parent_end:int}|null
     */
    public static function sibling(int $start, int $prefix): ?array
    {
        if ($prefix <= 0) return null;
        $size = self::blockSize($prefix);
        $parentStart = $start & self::netmask($prefix - 1);
        $sibStart = $start === $parentStart ? $parentStart + $size : $parentStart;
        return [
            'prefix'       => $prefix,
            'start'        => $sibStart,
            'end'          => $sibStart + $size - 1,
            'parent_start' => $parentStart,
            'parent_end'   => $parentStart + self::blockSize($prefix - 1) - 1,
        ];
    }

    /**
     * Number of usable host addresses by RFC 1918 convention:
     *   /31 and /32 → equal to total (RFC 3021 / single host)
     *   else        → total - 2 (network + broadcast unusable)
     */
    public static function usableCount(int $prefix): int
    {
        $total = self::blockSize($prefix);
        return $prefix >= 31 ? $total : max(0, $total - 2);
    }

    private static function assertPrefix(int $p): void
    {
        if ($p < 0 || $p > 32) {
            throw new \InvalidArgumentException("v4 prefix out of range: $p");
        }
    }
}
