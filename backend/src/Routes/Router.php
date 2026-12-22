<?php

declare(strict_types=1);

namespace App\Routes;

use App\Exceptions\MethodNotAllowedException;
use App\Exceptions\NotFoundException;
use App\Http\Request;

final class Router
{
    /** @var list<array{method: string, path: string, regex: string, paramNames: list<string>, handler: callable}> */
    private array $routes = [];

    private string $groupPrefix = '';

    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function put(string $path, callable $handler): void
    {
        $this->add('PUT', $path, $handler);
    }

    public function patch(string $path, callable $handler): void
    {
        $this->add('PATCH', $path, $handler);
    }

    public function delete(string $path, callable $handler): void
    {
        $this->add('DELETE', $path, $handler);
    }

    public function group(string $prefix, callable $callback): void
    {
        $previousPrefix = $this->groupPrefix;
        $this->groupPrefix = $this->normalizePath($previousPrefix . '/' . ltrim($prefix, '/'));
        try {
            $callback($this);
        } finally {
            $this->groupPrefix = $previousPrefix;
        }
    }

    public function add(string $method, string $path, callable $handler): void
    {
        $fullPath = $this->groupPrefix === '' || $this->groupPrefix === '/'
            ? $path
            : $this->groupPrefix . '/' . ltrim($path, '/');

        $normalizedPath = $this->normalizePath($fullPath);
        [$regex, $paramNames] = $this->compilePattern($normalizedPath);

        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => $normalizedPath,
            'regex' => $regex,
            'paramNames' => $paramNames,
            'handler' => $handler,
        ];
    }

    public function dispatch(Request $request): void
    {
        $normalizedPath = $this->normalizePath($request->path());
        $method = strtoupper($request->method());

        $allowedMethods = [];

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $normalizedPath, $matches) === 1) {
                if ($route['method'] === $method) {
                    $params = [];
                    foreach ($route['paramNames'] as $name) {
                        if (isset($matches[$name])) {
                            $params[$name] = $matches[$name];
                        }
                    }
                    $boundRequest = $request->withRouteParams($params);
                    ($route['handler'])($boundRequest);
                    return;
                }
                $allowedMethods[] = $route['method'];
            }
        }

        if ($allowedMethods !== []) {
            throw new MethodNotAllowedException(array_values(array_unique($allowedMethods)));
        }

        throw new NotFoundException('Route not found.');
    }

    private function normalizePath(string $path): string
    {
        $trimmed = '/' . trim($path, '/');
        return $trimmed === '' ? '/' : $trimmed;
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function compilePattern(string $normalizedPath): array
    {
        $paramNames = [];
        $regex = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)(?::([^}]+))?\}/',
            static function (array $m) use (&$paramNames): string {
                $name = $m[1];
                $constraint = $m[2] ?? '[^/]+';
                $paramNames[] = $name;
                return '(?P<' . $name . '>' . $constraint . ')';
            },
            $normalizedPath
        );

        return ['#^' . $regex . '$#', $paramNames];
    }
}
