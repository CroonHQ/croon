<?php

declare(strict_types=1);

namespace Croon\Users;

/**
 * Hashes and checks passwords with PHP's default algorithm. It exists so the
 * cost is one decision in one place: installations use PHP's own default,
 * which grows with PHP releases, and the test suite passes a low bcrypt cost
 * because hashing at full cost would make most of its run time.
 */
final readonly class PasswordHasher
{
    /**
     * @param  int|null  $cost  bcrypt cost, or null for PHP's default
     */
    public function __construct(private ?int $cost = null) {}

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT, $this->options());
    }

    public function verify(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * Whether `$hash` was made with another algorithm or cost, so it should
     * be replaced the next time the person signs in.
     */
    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_DEFAULT, $this->options());
    }

    /**
     * @return array{cost?: int}
     */
    private function options(): array
    {
        return $this->cost === null ? [] : ['cost' => $this->cost];
    }
}
