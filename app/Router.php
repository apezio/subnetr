<?php
declare(strict_types=1);

namespace App;

final class Router
{
    /** @var array<string, array<string, callable|array>> */
    private array $routes = ['GET' => [], 'POST' => []];

    public function get(string $path, callable|array $handler): void
    {
        $this->routes['GET'][$path] = $handler;
    }

    public function post(string $path, callable|array $handler): void
    {
        $this->routes['POST'][$path] = $handler;
    }

    public function dispatch(string $method, string $path): void
    {
        $path = rtrim($path, '/') ?: '/';
        $method = strtoupper($method);
        if (!isset($this->routes[$method])) {
            $this->methodNotAllowed();
            return;
        }
        foreach ($this->routes[$method] as $pattern => $handler) {
            $params = $this->match($pattern, $path);
            if ($params !== null) {
                if (!is_callable($handler)) {
                    throw new \RuntimeException("Handler for $method $pattern is not callable");
                }
                $handler($params);
                return;
            }
        }
        $this->notFound($path);
    }

    /** @return array<string,string>|null */
    private function match(string $pattern, string $path): ?array
    {
        if (!str_contains($pattern, '{')) {
            return $pattern === $path ? [] : null;
        }
        $regex = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[^/]+)', $pattern);
        if (!preg_match('#^' . $regex . '$#', $path, $m)) {
            return null;
        }
        return array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
    }

    private function notFound(string $path): void
    {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        $safe = htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
        echo "<!doctype html><meta charset=\"utf-8\"><title>404</title><h1>Not found</h1><p><code>{$safe}</code></p>";
    }

    private function methodNotAllowed(): void
    {
        http_response_code(405);
        header('Content-Type: text/plain; charset=utf-8');
        echo "405 Method Not Allowed";
    }
}
