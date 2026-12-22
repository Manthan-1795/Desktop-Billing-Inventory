<?php

declare(strict_types=1);

namespace App\Exceptions;

final class ConflictException extends HttpException
{
    /**
     * @param array<string, mixed> $errors
     */
    public function __construct(string $message = 'Resource conflict.', array $errors = [])
    {
        parent::__construct($message, 409, $errors);
    }
}
