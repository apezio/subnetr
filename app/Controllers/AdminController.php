<?php
declare(strict_types=1);

namespace App\Controllers;

use App\AuditLog;
use App\Auth;
use App\Db;
use App\Session;
use App\View;

final class AdminController
{
    public static function index(): void
    {
        Auth::requireLogin();
        $admins = Db::all(
            'SELECT id, username, display_name, is_active, created_at, last_login_at
             FROM admins ORDER BY is_active DESC, username ASC'
        );
        View::render('admins/index', [
            'title'  => 'Admins',
            'admins' => $admins,
            'flash'  => self::popFlash(),
        ]);
    }

    public static function create(): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $username     = trim((string) ($_POST['username'] ?? ''));
        $display_name = trim((string) ($_POST['display_name'] ?? ''));
        $password     = (string) ($_POST['password'] ?? '');

        if (!self::validUsername($username) || $display_name === '' || strlen($password) < 12) {
            self::flash('error', 'Username must be 1–64 chars [a-z0-9._-], display name required, password ≥ 12 chars.');
            header('Location: /admins', true, 302);
            return;
        }

        $exists = Db::row('SELECT id FROM admins WHERE username = :u', ['u' => $username]);
        if ($exists) {
            self::flash('error', "Username '$username' already exists.");
            header('Location: /admins', true, 302);
            return;
        }

        $hash = password_hash($password, PASSWORD_ARGON2ID);
        Db::exec(
            'INSERT INTO admins (username, password_hash, display_name, is_active, created_at)
             VALUES (:u, :h, :d, 1, :t)',
            ['u' => $username, 'h' => $hash, 'd' => $display_name, 't' => Db::now()]
        );
        $newId = (int) Db::pdo()->lastInsertId();
        AuditLog::record(
            'admin.create',
            'admin',
            $username,
            "Created admin $username",
            Auth::currentId(),
            null,
            ['id' => $newId, 'username' => $username, 'display_name' => $display_name]
        );

        self::flash('ok', "Created admin '$username'.");
        header('Location: /admins', true, 302);
    }

    /** @param array<string,string> $params */
    public static function update(array $params): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $id = (int) $params['id'];
        $before = Db::row('SELECT id, username, display_name FROM admins WHERE id = :id', ['id' => $id]);
        if (!$before) {
            http_response_code(404);
            echo "Admin not found";
            return;
        }

        $display_name = trim((string) ($_POST['display_name'] ?? ''));
        $newPassword  = (string) ($_POST['password'] ?? '');

        if ($display_name === '') {
            self::flash('error', 'Display name required.');
            header('Location: /admins', true, 302);
            return;
        }

        if ($newPassword !== '' && strlen($newPassword) < 12) {
            self::flash('error', 'New password must be ≥ 12 chars (or blank to leave unchanged).');
            header('Location: /admins', true, 302);
            return;
        }

        Db::exec('UPDATE admins SET display_name = :d WHERE id = :id', ['d' => $display_name, 'id' => $id]);
        if ($newPassword !== '') {
            $hash = password_hash($newPassword, PASSWORD_ARGON2ID);
            Db::exec('UPDATE admins SET password_hash = :h WHERE id = :id', ['h' => $hash, 'id' => $id]);
        }

        AuditLog::record(
            'admin.update',
            'admin',
            $before['username'],
            "Updated admin {$before['username']}" . ($newPassword !== '' ? ' (password changed)' : ''),
            Auth::currentId(),
            $before,
            ['id' => $id, 'username' => $before['username'], 'display_name' => $display_name, 'password_changed' => $newPassword !== '']
        );

        self::flash('ok', "Updated admin '{$before['username']}'.");
        header('Location: /admins', true, 302);
    }

    /** @param array<string,string> $params */
    public static function disable(array $params): void
    {
        Auth::requireLogin();
        Session::requireCsrf();

        $id = (int) $params['id'];
        if ($id === Auth::currentId()) {
            self::flash('error', "You can't disable your own account.");
            header('Location: /admins', true, 302);
            return;
        }

        $row = Db::row('SELECT id, username, is_active FROM admins WHERE id = :id', ['id' => $id]);
        if (!$row) {
            http_response_code(404);
            echo "Admin not found";
            return;
        }

        $newState = (int) $row['is_active'] === 1 ? 0 : 1;
        Db::exec('UPDATE admins SET is_active = :s WHERE id = :id', ['s' => $newState, 'id' => $id]);
        AuditLog::record(
            $newState === 0 ? 'admin.disable' : 'admin.enable',
            'admin',
            $row['username'],
            ($newState === 0 ? 'Disabled' : 'Enabled') . " admin {$row['username']}",
            Auth::currentId(),
            $row,
            ['id' => $id, 'is_active' => $newState]
        );

        self::flash('ok', ($newState === 0 ? 'Disabled' : 'Enabled') . " '{$row['username']}'.");
        header('Location: /admins', true, 302);
    }

    private static function validUsername(string $u): bool
    {
        return preg_match('/^[a-z0-9._-]{1,64}$/', $u) === 1;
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
}
