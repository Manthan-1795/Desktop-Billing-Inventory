<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Exceptions\ForbiddenException;
use App\Exceptions\UnauthorizedException;
use App\Http\Request;
use App\Services\AuthService;

final class AuthMiddleware
{
    public static function extractBearerToken(Request $request): ?string
    {
        $header = $request->header('authorization') ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
        if (is_string($header) && preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($header), $m) === 1) {
            return strtolower($m[1]);
        }
        return null;
    }

    public static function requireAuth(Request $request): array
    {
        return self::requireRole($request);
    }

    /**
     * @param list<string> $allowedRoles
     */
    public static function requireRole(Request $request, array $allowedRoles = []): array
    {
        $token = self::extractBearerToken($request);
        if ($token === null) {
            throw new UnauthorizedException('Authentication required.');
        }

        $session = (new AuthService())->validateToken($token);
        if ($session === null) {
            throw new UnauthorizedException('Session expired or invalid.');
        }

        $role = $session['user']['role'] ?? '';
        if ($allowedRoles !== [] && !in_array($role, $allowedRoles, true)) {
            throw new ForbiddenException('Insufficient permissions for this operation.');
        }

        return $session['user'];
    }
}
