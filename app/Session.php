<?php
declare(strict_types=1);

namespace App;

final class Session
{
    private static bool $started = false;

    public static function start(): void
    {
        if (self::$started) {
            return;
        }
        $cfg = Config::get('session');
        $name = $cfg['name'] ?? 'subnetr_sid';
        $lifetime = (int) ($cfg['cookie_seconds'] ?? 0);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_name($name);
            // Keep the server-side session file alive at least as long as the cookie
            // so the GC doesn't reap an otherwise-valid long-lived session.
            if ($lifetime > 0) {
                ini_set('session.gc_maxlifetime', (string) $lifetime);
            }
            session_set_cookie_params([
                'lifetime' => $lifetime,
                'path'     => '/',
                'secure'   => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Strict',
            ]);
            session_start();
            // Slide the cookie's expiry forward on each visit so an actively-used
            // session keeps renewing the full window from the last request.
            if ($lifetime > 0 && isset($_COOKIE[$name])) {
                setcookie($name, session_id(), [
                    'expires'  => time() + $lifetime,
                    'path'     => '/',
                    'secure'   => self::isHttps(),
                    'httponly' => true,
                    'samesite' => 'Strict',
                ]);
            }
        }
        self::$started = true;
        self::enforceTimeouts((int) $cfg['idle_seconds'], (int) $cfg['absolute_seconds']);
    }

    private static function enforceTimeouts(int $idle, int $absolute): void
    {
        $now = time();
        $started = $_SESSION['_started_at'] ?? null;
        $touched = $_SESSION['_last_seen']  ?? null;
        if ($started !== null && ($now - $started > $absolute)) {
            self::destroy();
            return;
        }
        if ($touched !== null && ($now - $touched > $idle)) {
            self::destroy();
            return;
        }
        $_SESSION['_last_seen'] = $now;
        $_SESSION['_started_at'] = $started ?? $now;
    }

    public static function login(int $adminId): void
    {
        self::start();
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $adminId;
        $_SESSION['_started_at'] = time();
        $_SESSION['_last_seen']  = time();
    }

    public static function destroy(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $p = session_get_cookie_params();
                setcookie(session_name(), '', [
                    'expires'  => time() - 42000,
                    'path'     => $p['path'],
                    'secure'   => $p['secure'],
                    'httponly' => $p['httponly'],
                    'samesite' => $p['samesite'] ?? 'Strict',
                ]);
            }
            session_destroy();
        }
        self::$started = false;
    }

    public static function adminId(): ?int
    {
        self::start();
        $id = $_SESSION['admin_id'] ?? null;
        return is_int($id) ? $id : null;
    }

    public static function csrfToken(): string
    {
        self::start();
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        self::start();
        $expected = $_SESSION['_csrf'] ?? '';
        if ($expected === '' || $token === null || $token === '') {
            return false;
        }
        return hash_equals($expected, $token);
    }

    public static function requireCsrf(): void
    {
        $token = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (!self::verifyCsrf(is_string($token) ? $token : null)) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo "Bad or missing CSRF token";
            exit;
        }
    }

    private static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
            return true;
        }
        return false;
    }
}
