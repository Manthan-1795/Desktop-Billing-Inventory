<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Request;
use App\Middleware\AuthMiddleware;
use App\Services\AuthService;
use App\Services\JsonResponse;
use App\Validators\Validator;

final class AuthController
{
    private AuthService $auth;

    public function __construct(?AuthService $auth = null)
    {
        $this->auth = $auth ?? new AuthService();
    }

    public function status(Request $request): void
    {
        $token = AuthMiddleware::extractBearerToken($request);
        JsonResponse::success('Authentication status retrieved.', $this->auth->status($token));
    }

    public function setup(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'full_name' => 'required|string|min:2|max:120',
            'username' => 'required|string|min:3|max:80',
            'email' => 'nullable|email|max:150',
            'password' => 'required|string|min:8|max:128',
        ]);

        $session = $this->auth->setupAdmin($data);
        JsonResponse::success('Administrator account created.', $session, 201);
    }

    public function login(Request $request): void
    {
        $data = Validator::validate($request->all(), [
            'username' => 'required|string|min:1|max:150',
            'password' => 'required|string|min:1|max:128',
        ]);

        $session = $this->auth->login($data['username'], $data['password']);
        JsonResponse::success('Logged in successfully.', $session);
    }

    public function logout(Request $request): void
    {
        $token = AuthMiddleware::extractBearerToken($request);
        $this->auth->logout($token);
        JsonResponse::success('Logged out successfully.');
    }
}
