<?php
declare(strict_types=1);

namespace App;

final class Config
{
    /** @var array<string,mixed>|null */
    private static ?array $data = null;

    /** @return array<string,mixed> */
    private static function load(): array
    {
        if (self::$data === null) {
            $path = APP_ROOT . '/config/config.php';
            if (!is_file($path)) {
                throw new \RuntimeException('config/config.php missing — see config/config.sample.php');
            }
            $data = require $path;
            if (!is_array($data)) {
                throw new \RuntimeException('config/config.php must return an array');
            }
            self::$data = $data;
        }
        return self::$data;
    }

    public static function get(string $section): array
    {
        $d = self::load();
        if (!isset($d[$section]) || !is_array($d[$section])) {
            throw new \RuntimeException("Missing config section: $section");
        }
        return $d[$section];
    }
}
