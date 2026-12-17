<?php

declare(strict_types=1);

namespace App\Contracts;

interface Authenticator
{
    /**
     * @return array{token: string, must_change: bool}
     */
    public function login(string $email, string $password): array;
}
