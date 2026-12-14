<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Auth\Actor;
use Croon\Users\UserStatus;

/**
 * People in a complete package, opt-in and encrypted
 * (`private/users.json`): every account with its password hash (never a
 * password: there is none to carry), role, and status, and the custom
 * roles. Sessions, invitation and reset links never travel. Importing
 * writes them by UUID, roles first: an account with the UUID is updated,
 * others are added. It never touches the account of whoever imports, nor
 * an account whose email another account here already uses, nor one
 * whose role is not here (each is listed as `skipped`, with why), so
 * nobody loses their way in and nobody gets a role this installation
 * does not know.
 */
final readonly class PeoplePart
{
    public const array USER_COLUMNS = ['id', 'email', 'name', 'password_hash', 'role', 'status', 'last_sign_in_at', 'created_at', 'updated_at'];

    public const array ROLE_COLUMNS = ['id', 'name', 'description', 'permissions', 'scope', 'created_at', 'updated_at'];

    public function __construct(private TableRows $rows) {}

    /**
     * @return array{users: list<array<string, string|int|null>>, roles: list<array<string, string|int|null>>}
     */
    public function export(): array
    {
        return ['users' => $this->rows->all('users', self::USER_COLUMNS), 'roles' => $this->rows->all('roles', self::ROLE_COLUMNS)];
    }

    /**
     * @param  array<mixed>  $data  as `export()` wrote it
     * @return array{users: array{created: int, updated: int, skipped: list<array{email: string, reason: string}>}, roles: array{created: int, updated: int}}
     *
     * @throws PackageRefused `package_invalid` when a row is not one this format writes
     */
    public function import(array $data, Actor $actor): array
    {
        $result = ['users' => ['created' => 0, 'updated' => 0, 'skipped' => []], 'roles' => ['created' => 0, 'updated' => 0]];

        foreach (TableRows::listed($data, 'roles') as $entry) {
            $row = TableRows::only($entry, self::ROLE_COLUMNS) ?? throw new PackageRefused('package_invalid');
            $result['roles'][$this->rows->upsert('roles', $row) ? 'created' : 'updated']++;
        }

        foreach (TableRows::listed($data, 'users') as $entry) {
            $row = TableRows::only($entry, self::USER_COLUMNS);
            $email = $row['email'] ?? null;

            if ($row === null || ! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false || UserStatus::tryFrom((string) $row['status']) === null) {
                throw new PackageRefused('package_invalid');
            }

            $holder = $this->rows->idWhere('users', 'email', $email);
            $reason = match (true) {
                $row['id'] === $actor->id || ($holder !== null && $holder === $actor->id) => 'current_account',
                $holder !== null && $holder !== $row['id'] => 'email_taken',
                ! $this->rows->roleExists((string) $row['role']) => 'role_missing',
                default => null,
            };

            if ($reason !== null) {
                $result['users']['skipped'][] = ['email' => $email, 'reason' => $reason];

                continue;
            }

            $result['users'][$this->rows->upsert('users', $row) ? 'created' : 'updated']++;
        }

        return $result;
    }
}
