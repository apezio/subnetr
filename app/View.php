<?php
declare(strict_types=1);

namespace App;

final class View
{
    /** @param array<string,mixed> $vars */
    public static function render(string $template, array $vars = [], ?string $layout = 'layout'): void
    {
        $content = self::capture($template, $vars);
        if ($layout === null) {
            echo $content;
            return;
        }
        echo self::capture($layout, $vars + ['content' => $content]);
    }

    /** @param array<string,mixed> $vars */
    public static function fragment(string $template, array $vars = []): void
    {
        echo self::capture($template, $vars);
    }

    /** @param array<string,mixed> $vars */
    private static function capture(string $template, array $vars): string
    {
        $file = APP_ROOT . '/app/views/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("View not found: $template");
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        require $file;
        return (string) ob_get_clean();
    }

    public static function e(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}
