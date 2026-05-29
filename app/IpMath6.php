<?php
declare(strict_types=1);

namespace App;

/**
 * Pure IPv6 subnet math — the v6 counterpart to {@see IpMath}. No I/O, no globals.
 *
 * A 128-bit address is represented as the 16-byte, big-endian binary string that
 * inet_pton() produces. PHP's bitwise operators (& | ^ ~) act byte-wise on two
 * equal-length strings, so netmasking, alignment checks and sibling math need no
 * bignum extension; the same bytes also sort numerically when compared as SQLite
 * BLOBs, so range queries work directly on start_v6/end_v6.
 */
final class IpMath6
{
    public const BYTES = 16;
    public const BITS  = 128;

    /** Parse "a::b" → 16-byte binary, or null if not a valid IPv6 literal. */
    public static function ipToBin(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }
        $bin = @inet_pton($ip);
        return ($bin !== false && strlen($bin) === self::BYTES) ? $bin : null;
    }

    /** 16-byte binary → canonical compressed text (e.g. "2001:db8::1"). */
    public static function binToIp(string $bin): string
    {
        if (strlen($bin) !== self::BYTES) {
            throw new \InvalidArgumentException('v6 binary must be 16 bytes');
        }
        $ip = @inet_ntop($bin);
        if ($ip === false) {
            throw new \InvalidArgumentException('invalid v6 binary');
        }
        return $ip;
    }

    /** Netmask as a 16-byte string: the top $prefix bits set to 1. */
    public static function netmaskBin(int $prefix): string
    {
        self::assertPrefix($prefix);
        $bytes = array_fill(0, self::BYTES, 0);
        $full = intdiv($prefix, 8);
        $rem  = $prefix % 8;
        for ($i = 0; $i < $full; $i++) {
            $bytes[$i] = 0xFF;
        }
        if ($rem > 0) {
            $bytes[$full] = (0xFF << (8 - $rem)) & 0xFF;
        }
        return self::pack($bytes);
    }

    /** Host-bit mask (inverse of the netmask). */
    public static function wildcardBin(int $prefix): string
    {
        return ~self::netmaskBin($prefix);
    }

    /**
     * Parse "addr/N" into normalized parts. Returns null on any error, including
     * an unaligned network (e.g. "2001:db8::1/64").
     *
     * @return array{family:string,prefix:int,start_bin:string,end_bin:string}|null
     */
    public static function parseCidr(string $s): ?array
    {
        $s = trim($s);
        if ($s === '' || !str_contains($s, '/')) {
            return null;
        }
        [$ip, $p] = explode('/', $s, 2);
        if (!ctype_digit($p)) {
            return null;
        }
        $prefix = (int) $p;
        if ($prefix < 0 || $prefix > self::BITS) {
            return null;
        }
        $start = self::ipToBin($ip);
        if ($start === null) {
            return null;
        }
        $mask = self::netmaskBin($prefix);
        if (($start & $mask) !== $start) {
            return null; // unaligned
        }
        return [
            'family'    => 'v6',
            'prefix'    => $prefix,
            'start_bin' => $start,
            'end_bin'   => self::endAddrBin($start, $prefix),
        ];
    }

    /** Last address of a /prefix block: set every host bit to 1. */
    public static function endAddrBin(string $start, int $prefix): string
    {
        return $start | self::wildcardBin($prefix);
    }

    public static function formatCidr(string $bin, int $prefix): string
    {
        return self::binToIp($bin) . '/' . $prefix;
    }

    public static function contains(string $start, string $end, string $ip): bool
    {
        return strcmp($ip, $start) >= 0 && strcmp($ip, $end) <= 0;
    }

    public static function overlaps(string $s1, string $e1, string $s2, string $e2): bool
    {
        return strcmp($s1, $e2) <= 0 && strcmp($e1, $s2) >= 0;
    }

    /**
     * For a /p block, the sibling /p that joins with it into a /(p-1) parent.
     * Returns null when p == 0 (a /0 has no parent). Binary analog of
     * {@see IpMath::sibling()}.
     *
     * @return array{prefix:int,start_bin:string,end_bin:string,parent_start_bin:string,parent_end_bin:string}|null
     */
    public static function siblingBin(string $start, int $prefix): ?array
    {
        if ($prefix <= 0) {
            return null;
        }
        $parentStart = $start & self::netmaskBin($prefix - 1);
        // The sibling differs only in the bit the parent's mask drops (bit prefix-1).
        $sibStart = $start ^ self::oneBitBin($prefix - 1);
        return [
            'prefix'           => $prefix,
            'start_bin'        => $sibStart,
            'end_bin'          => self::endAddrBin($sibStart, $prefix),
            'parent_start_bin' => $parentStart,
            'parent_end_bin'   => self::endAddrBin($parentStart, $prefix - 1),
        ];
    }

    /**
     * The size of a /prefix block (2^(128-prefix)) as a 16-byte string, suitable
     * for stepping from one aligned child to the next via {@see addBin()}.
     * Equivalent to a single set bit at position (prefix-1) from the MSB.
     */
    public static function blockSizeBin(int $prefix): string
    {
        self::assertPrefix($prefix);
        if ($prefix === 0) {
            // 2^128 doesn't fit in 16 bytes; callers never step a /0.
            throw new \InvalidArgumentException('blockSizeBin undefined for /0');
        }
        return self::oneBitBin($prefix - 1);
    }

    /** Big-endian 16-byte addition (final carry-out is discarded). */
    public static function addBin(string $a, string $b): string
    {
        $out   = array_fill(0, self::BYTES, 0);
        $carry = 0;
        for ($i = self::BYTES - 1; $i >= 0; $i--) {
            $sum = ord($a[$i]) + ord($b[$i]) + $carry;
            $out[$i] = $sum & 0xFF;
            $carry   = $sum >> 8;
        }
        return self::pack($out);
    }

    /**
     * Human label for a block's address count. The true count (2^(128-prefix)) is
     * astronomically large and meaningless as a utilization figure, so we render
     * it as a power of two rather than a decimal.
     */
    public static function addressCountLabel(int $prefix): string
    {
        self::assertPrefix($prefix);
        $n = self::BITS - $prefix;
        return $n === 0 ? '1' : ('2^' . $n);
    }

    // ---- helpers --------------------------------------------------------

    /** A 16-byte string with a single bit set, $bit counted from the MSB (0..127). */
    private static function oneBitBin(int $bit): string
    {
        $bytes = array_fill(0, self::BYTES, 0);
        $byte  = intdiv($bit, 8);
        $bytes[$byte] = 1 << (7 - ($bit % 8));
        return self::pack($bytes);
    }

    /** @param list<int> $bytes */
    private static function pack(array $bytes): string
    {
        return implode('', array_map('chr', $bytes));
    }

    private static function assertPrefix(int $p): void
    {
        if ($p < 0 || $p > self::BITS) {
            throw new \InvalidArgumentException("v6 prefix out of range: $p");
        }
    }
}
