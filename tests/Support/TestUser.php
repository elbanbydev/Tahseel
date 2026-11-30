<?php

declare(strict_types=1);

namespace Tahseel\Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A signed-in user for the panel tests, without pulling in an application's
 * user model.
 */
final class TestUser implements Authenticatable
{
    public function __construct(
        public int $id = 1,
        public string $email = 'admin@example.com',
    ) {}

    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): mixed
    {
        return $this->id;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): ?string
    {
        return null;
    }
}
