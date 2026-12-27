<?php
/**
 * Minimal path router. Segments in {braces} are passed to the handler.
 */
declare(strict_types=1);

namespace App;

use RuntimeException;

final class Router
{
    /** @var array<int,array{pattern:string,regex:string,params:array<int,string>,handler:callable,methods:array<int,string>}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    /** Same handler for GET and POST (used by a few forms). */
    public function any(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
        $this->add('POST', $pattern, $handler);
    }

    private function add(string $method, string $pattern, callable $handler): void
    {
        $params   = [];
        $regex    = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            static function (array $m) use (&$params): string {
                $params[] = $m[1];
                return '([^/]+)';
            },
            $pattern
        );

        $this->routes[] = [
            'pattern' => $pattern,
            'regex'   => '#^' . $regex . '$#',
            'params'  => $params,
            'handler' => $handler,
            'methods' => [$method],
        ];
    }

    public function dispatch(string $method, string $path): void
    {
        $path   = trim($path, '/');
        $method = strtoupper($method);
        $pathMatched = false;

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $matches)) {
                continue;
            }
            $pathMatched = true;
            if (!in_array($method, $route['methods'], true)) {
                continue;
            }
            array_shift($matches);
            $args = [];
            foreach ($route['params'] as $i => $name) {
                $args[$name] = $matches[$i] ?? null;
            }
            ($route['handler'])($args);
            return;
        }

        if ($pathMatched) {
            http_response_code(405);
            layout('site', 'errors/error', [
                'pageTitle' => 'Method not allowed',
                'code'      => 405,
                'heading'   => 'Method not allowed',
                'message'   => 'That action cannot be performed with a ' . strtolower($method) . ' request.',
                'activeNav' => '',
            ]);
        }

        http_response_code(404);
        layout('site', 'errors/error', [
            'pageTitle' => 'Page not found',
            'code'      => 404,
            'heading'   => 'Page not found',
            'message'   => 'We could not find the page you were looking for. It may have been moved or removed.',
            'activeNav' => '',
        ]);
    }
}
