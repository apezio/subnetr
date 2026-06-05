<?php
declare(strict_types=1);

namespace App;

final class Auth
{
    /** @var array<string,mixed>|null */
    private static ?array $cache = null;

    /** @return array<string,mixed>|null */
    public static function current(): ?array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $id = Session::adminId();
        if ($id === null) {
            return null;
        }
        $row = Db::row(
            'SELECT id, username, display_name, is_active, show_ipv6, show_ptr FROM admins WHERE id = :id',
            ['id' => $id]
        );
        if (!$row || (int) $row['is_active'] !== 1) {
            Session::destroy();
            return null;
        }
        self::$cache = $row;
        return $row;
    }

    public static function requireLogin(): void
    {
        if (self::current() === null) {
            $back = $_SERVER['REQUEST_URI'] ?? '/';
            header('Location: /login?next=' . urlencode($back), true, 302);
            exit;
        }
    }

    public static function currentId(): int
    {
        $me = self::current();
        if ($me === null) {
            throw new \RuntimeException('Auth::currentId called when not logged in');
        }
        return (int) $me['id'];
    }

    /**
     * Per-admin "show IPv6" preference. Defaults to true when not logged in or
     * the column is somehow absent, so callers never accidentally hide v4.
     */
    public static function showIpv6(): bool
    {
        $me = self::current();
        return $me === null ? true : (int) ($me['show_ipv6'] ?? 1) === 1;
    }

    /**
     * Per-admin "show PTR" preference. Defaults to false (off) when not logged
     * in or the column is absent, so we never hit PowerDNS unless an admin has
     * explicitly opted in.
     */
    public static function showPtr(): bool
    {
        $me = self::current();
        return $me === null ? false : (int) ($me['show_ptr'] ?? 0) === 1;
    }
}
