<?php

declare(strict_types=1);

namespace App\Http;

use App\Exceptions\BadRequestException;

final class Request
{
    private string $method;
    private string $path;
    /** @var array<string, mixed> */
    private array $query;
    /** @var array<string, mixed> */
    private array $body;
    /** @var array<string, string> */
    private array $routeParams;
    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, string> $routeParams
     * @param array<string, string> $headers
     */
    public function __construct(
        string $method,
        string $path,
        array $query = [],
        array $body = [],
        array $routeParams = [],
        array $headers = []
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->query = $query;
        $this->body = $body;
        $this->routeParams = $routeParams;
        $this->headers = $headers;
    }

    public static function capture(?string $rawBodyOverride = null): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $headers = self::extractHeaders();

        $rawBody = $rawBodyOverride ?? file_get_contents('php://input');
        $body = [];

        if (is_string($rawBody) && trim($rawBody) !== '') {
            $contentType = strtolower($headers['content-type'] ?? ($_SERVER['CONTENT_TYPE'] ?? ''));
            if (
                in_array($method, ['POST', 'PUT', 'PATCH'], true)
                && $contentType !== ''
                && !str_contains($contentType, 'application/json')
            ) {
                throw new BadRequestException('Unsupported Content-Type. Expected application/json.');
            }

            $decoded = json_decode($rawBody, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                throw new BadRequestException('Invalid JSON request payload.');
            }
            $body = $decoded;
        }

        return new self($method, $path, $_GET ?? [], $body, [], $headers);
    }

    public function withRouteParams(array $params): self
    {
        $clone = clone $this;
        $clone->routeParams = $params;
        return $clone;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->body) ? $this->body[$key] : $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->body;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->query) ? $this->query[$key] : $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function allQuery(): array
    {
        return $this->query;
    }

    public function param(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->routeParams) ? $this->routeParams[$key] : $default;
    }

    /**
     * @return array<string, string>
     */
    public function params(): array
    {
        return $this->routeParams;
    }

    public function header(string $key, ?string $default = null): ?string
    {
        $lower = strtolower($key);
        return $this->headers[$lower] ?? $default;
    }

    /**
     * @return array<string, string>
     */
    private static function extractHeaders(): array
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $name = strtolower(str_replace('_', '-', $key));
                $headers[$name] = $value;
            }
        }
        return $headers;
    }
}
