<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\SystemClock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;

/**
 * Stores the people who sign in to the panel. Emails are stored in lower
 * case, so they are unique whatever case people type them in; passwords
 * only as hashes. Invited people have an empty hash, which no password
 * matches, until they accept their invitation.
 */
final readonly class UserRepository
{
    private const string COLUMNS = 'id, email, name, role, status, last_sign_in_at, created_at';

    public function __construct(
        private Connection $connection,
        private Clock $clock = new SystemClock(),
        private PasswordHasher $passwords = new PasswordHasher(),
    ) {}

    public function find(string $id): ?User
    {
        return $this->first('id = :id', ['id' => $id]);
    }

    public function findByEmail(string $email): ?User
    {
        return $this->first('email = :email', ['email' => self::normalizeEmail($email)]);
    }

    /**
     * Everyone but deleted people.
     *
     * @return list<User> in the order they joined
     */
    public function all(): array
    {
        return array_map(User::fromRow(...), $this->connection->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->connection->table('users') . ' WHERE status <> :deleted ORDER BY created_at, id',
            ['deleted' => UserStatus::Deleted->value],
        ));
    }

    /**
     * Returns the active user with this email and the password they signed
     * in with, or null. Unknown emails, people who are invited or
     * deactivated, and wrong passwords take as long as each other, so
     * response times do not reveal which emails exist.
     */
    public function findByCredentials(string $email, string $password): ?User
    {
        $row = $this->connection->fetchAll(
            'SELECT ' . self::COLUMNS . ', password_hash FROM ' . $this->connection->table('users') . ' WHERE email = :email',
            ['email' => self::normalizeEmail($email)],
        )[0] ?? null;
        $hash = $row['password_hash'] ?? null;

        if ($row === null || ! is_string($hash) || $hash === '' || ($row['status'] ?? null) !== UserStatus::Active->value) {
            // Hashing costs the same as verifying with the current algorithm
            // and cost, whatever the PHP version.
            $this->passwords->hash($password);

            return null;
        }

        if (! $this->passwords->verify($password, $hash)) {
            return null;
        }

        $user = User::fromRow($row);

        if ($this->passwords->needsRehash($hash)) {
            $this->setPassword($user->id, $password);
        }

        return $user;
    }

    /**
     * Whether `$password` is the person's current password.
     */
    public function passwordMatches(string $id, string $password): bool
    {
        $hash = $this->connection->fetchValue(
            'SELECT password_hash FROM ' . $this->connection->table('users') . ' WHERE id = :id',
            ['id' => $id],
        );

        return is_string($hash) && $hash !== '' && $this->passwords->verify($password, $hash);
    }

    public function count(): int
    {
        $count = $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $this->connection->table('users'));

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Active people with the role `$role`.
     */
    public function countActive(string $role): int
    {
        $count = $this->connection->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->connection->table('users') . ' WHERE role = :role AND status = :status',
            ['role' => $role, 'status' => UserStatus::Active->value],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * The active person with the role `$role` who joined first, or null
     * when no one active has it.
     */
    public function firstActive(string $role): ?User
    {
        $row = $this->connection->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->connection->table('users')
            . ' WHERE role = :role AND status = :status ORDER BY created_at, id LIMIT 1',
            ['role' => $role, 'status' => UserStatus::Active->value],
        )[0] ?? null;

        return $row === null ? null : User::fromRow($row);
    }

    /**
     * Locks the active people with the role `$role` until the transaction
     * ends, so a count of them that follows stays true until then: a
     * no-op write that MySQL makes wait on those rows, and that takes
     * SQLite's database write lock.
     */
    public function lockActive(string $role): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('users') . ' SET role = role WHERE role = :role AND status = :status',
            ['role' => $role, 'status' => UserStatus::Active->value],
        );
    }

    /**
     * How many people have each role, by role ID: everyone but deleted
     * people, whose role no longer matters.
     *
     * @return array<string, int>
     */
    public function countByRole(): array
    {
        $counts = [];
        $rows = $this->connection->fetchAll(
            'SELECT role, COUNT(*) AS people FROM ' . $this->connection->table('users') . ' WHERE status <> :deleted GROUP BY role',
            ['deleted' => UserStatus::Deleted->value],
        );

        foreach ($rows as $row) {
            if (is_string($row['role']) && is_numeric($row['people'])) {
                $counts[$row['role']] = (int) $row['people'];
            }
        }

        return $counts;
    }

    /**
     * Stores a new, active user and returns its identifier, as the
     * installer does for the first admin. The password is kept only as a
     * hash.
     */
    public function create(string $name, string $email, string $password, string $role): string
    {
        return $this->insert($name, $email, $this->passwords->hash($password), $role, UserStatus::Active)->id;
    }

    /**
     * Stores an invited person, who has no password until they accept.
     */
    public function invite(string $email, string $name, string $role): User
    {
        return $this->insert($name, $email, '', $role, UserStatus::Invited);
    }

    /**
     * Makes an invited person active with the name and password they chose.
     */
    public function activate(string $id, string $name, string $password): void
    {
        $this->update($id, [
            'name' => $name,
            'password_hash' => $this->passwords->hash($password),
            'status' => UserStatus::Active->value,
        ]);
    }

    public function setPassword(string $id, string $password): void
    {
        $this->update($id, ['password_hash' => $this->passwords->hash($password)]);
    }

    public function setRole(string $id, string $role): void
    {
        $this->update($id, ['role' => $role]);
    }

    public function setStatus(string $id, UserStatus $status): void
    {
        $this->update($id, ['status' => $status->value]);
    }

    /**
     * Whether the person has a password, that is, ever accepted their
     * invitation.
     */
    public function hasPassword(string $id): bool
    {
        $hash = $this->connection->fetchValue(
            'SELECT password_hash FROM ' . $this->connection->table('users') . ' WHERE id = :id',
            ['id' => $id],
        );

        return is_string($hash) && $hash !== '';
    }

    /**
     * Erases a person, keeping only their ID, role, and when they joined:
     * no name, no password, and an email that is theirs alone and reaches
     * nobody (`.invalid` is reserved), so their own can be invited again.
     */
    public function erase(string $id): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('users')
            . ' SET name = :name, email = :email, password_hash = :hash, status = :status, last_sign_in_at = NULL, updated_at = :now WHERE id = :id',
            [
                'name' => '',
                'email' => "{$id}@deleted.invalid",
                'hash' => '',
                'status' => UserStatus::Deleted->value,
                'now' => Timestamp::format($this->clock->now()),
                'id' => $id,
            ],
        );
    }

    public function updateProfile(string $id, string $name, string $email): void
    {
        $this->update($id, ['name' => $name, 'email' => self::normalizeEmail($email)]);
    }

    public function recordSignIn(string $id): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('users') . ' SET last_sign_in_at = :now WHERE id = :id',
            ['now' => Timestamp::format($this->clock->now()), 'id' => $id],
        );
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function insert(string $name, string $email, string $passwordHash, string $role, UserStatus $status): User
    {
        $user = new User(
            id: Uuid::v7(),
            email: self::normalizeEmail($email),
            name: $name,
            role: $role,
            status: $status,
            lastSignInAt: null,
            createdAt: Timestamp::format($this->clock->now()),
        );

        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('users')
            . ' (id, email, name, password_hash, role, status, created_at, updated_at)'
            . ' VALUES (:id, :email, :name, :password_hash, :role, :status, :created_at, :created_at)',
            [
                'id' => $user->id,
                'email' => $user->email,
                'name' => $user->name,
                'password_hash' => $passwordHash,
                'role' => $user->role,
                'status' => $user->status->value,
                'created_at' => $user->createdAt,
            ],
        );

        return $user;
    }

    /**
     * @param  array<string, string>  $columns
     */
    private function update(string $id, array $columns): void
    {
        $assignments = implode(', ', array_map(static fn(string $column): string => "{$column} = :{$column}", array_keys($columns)));

        $this->connection->execute(
            'UPDATE ' . $this->connection->table('users') . " SET {$assignments}, updated_at = :updated_at WHERE id = :id",
            $columns + ['updated_at' => Timestamp::format($this->clock->now()), 'id' => $id],
        );
    }

    /**
     * @param  array<string, string>  $parameters
     */
    private function first(string $condition, array $parameters): ?User
    {
        $row = $this->connection->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM ' . $this->connection->table('users') . " WHERE {$condition}",
            $parameters,
        )[0] ?? null;

        return $row === null ? null : User::fromRow($row);
    }
}
