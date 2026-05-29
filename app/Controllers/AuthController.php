<?php
declare(strict_types=1);

namespace App\Controllers;

use App\AuditLog;
use App\Auth;
use App\Config;
use App\Db;
use App\Session;
use App\View;

final class AuthController
{
    public static function loginForm(): void
    {
        Session::start();
        if (Auth::current() !== null) {
            header('Location: /', true, 302);
            return;
        }
        $next = isset($_GET['next']) && is_string($_GET['next']) ? $_GET['next'] : '/';
        View::render('login', [
            'title' => 'Sign in',
            'next'  => self::safeNext($next),
            'error' => null,
        ], layout: null);
    }

    public static function loginSubmit(): void
    {
        Session::start();
        Session::requireCsrf();

        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $next     = self::safeNext((string) ($_POST['next'] ?? '/'));
        $ip       = self::clientIpBinary();
        $cfg      = Config::get('login');

        // Rate-limit by IP and by username over the configured window.
        $window = (int) $cfg['window_seconds'];
        $since = gmdate('Y-m-d H:i:s', time() - $window);
        $byIp = (int) Db::row(
            'SELECT COUNT(*) AS c FROM login_attempts
             WHERE ip = :ip AND success = 0 AND ts > :since',
            ['ip' => $ip, 'since' => $since]
        )['c'];
        $byUser = (int) Db::row(
            'SELECT COUNT(*) AS c FROM login_attempts
             WHERE username = :u AND success = 0 AND ts > :since',
            ['u' => $username, 'since' => $since]
        )['c'];

        if ($byIp >= (int) $cfg['max_per_ip_per_window'] || $byUser >= (int) $cfg['max_per_user_per_window']) {
            self::recordAttempt($ip, $username, false);
            AuditLog::record('auth.login.throttled', 'auth', $username !== '' ? $username : '-', 'Login throttled');
            self::renderLoginError($next, 'Too many recent attempts. Try again later.');
            return;
        }

        $row = Db::row(
            'SELECT id, password_hash, is_active, display_name FROM admins WHERE username = :u',
            ['u' => $username]
        );

        $ok = false;
        if ($row && (int) $row['is_active'] === 1 && password_verify($password, $row['password_hash'])) {
            $ok = true;
            if (password_needs_rehash($row['password_hash'], PASSWORD_ARGON2ID)) {
                $new = password_hash($password, PASSWORD_ARGON2ID);
                Db::exec('UPDATE admins SET password_hash = :h WHERE id = :id', ['h' => $new, 'id' => $row['id']]);
            }
        }

        self::recordAttempt($ip, $username, $ok);

        if (!$ok) {
            AuditLog::record(
                'auth.login.failed',
                'auth',
                $username !== '' ? $username : '-',
                'Failed login'
            );
            self::renderLoginError($next, 'Invalid credentials.');
            return;
        }

        Db::exec('UPDATE admins SET last_login_at = :t WHERE id = :id', ['t' => Db::now(), 'id' => $row['id']]);
        Session::login((int) $row['id']);
        AuditLog::record(
            'auth.login.success',
            'auth',
            $username,
            'Login from ' . self::clientIpString(),
            (int) $row['id']
        );

        header('Location: ' . $next, true, 302);
    }

    public static function logout(): void
    {
        Session::start();
        Session::requireCsrf();
        $me = Auth::current();
        if ($me !== null) {
            AuditLog::record('auth.logout', 'auth', $me['username'], 'Logout', (int) $me['id']);
        }
        Session::destroy();
        header('Location: /login', true, 302);
    }

    private static function recordAttempt(string $ipBin, string $username, bool $success): void
    {
        Db::exec(
            'INSERT INTO login_attempts (ts, ip, username, success) VALUES (:t, :ip, :u, :s)',
            ['t' => Db::nowSec(), 'ip' => $ipBin, 'u' => $username, 's' => $success ? 1 : 0]
        );
    }

    private static function renderLoginError(string $next, string $error): void
    {
        http_response_code(401);
        View::render('login', [
            'title' => 'Sign in',
            'next'  => $next,
            'error' => $error,
        ], layout: null);
    }

    private static function clientIpString(): string
    {
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    private static function clientIpBinary(): string
    {
        $ip = self::clientIpString();
        $bin = @inet_pton($ip);
        return $bin === false ? str_repeat("\0", 16) : str_pad($bin, 16, "\0", STR_PAD_LEFT);
    }

    private static function safeNext(string $next): string
    {
        // Only allow same-origin local paths to prevent open-redirect.
        if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//')) {
            return '/';
        }
        return $next;
    }
}
