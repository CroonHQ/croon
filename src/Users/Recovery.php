<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\SessionStore;
use Croon\OAuth\AgentConnections;
use Croon\Support\Clock;
use Croon\Validation\ValidationFailed;

/**
 * Regaining access without email or another administrator (see
 * https://croon.dev/docs/installation › Locked out of the panel): whoever can write to the
 * installation by FTP creates a file `storage/recover` holding a code of
 * their choosing (the sign-in screen suggests one), and the sign-in
 * screen then lets them choose a new password for the administrator who
 * signs in (`SignInLimit::soleAdministrator()`) by typing that code. Only
 * someone who wrote the file knows it, so seeing that recovery is open
 * gives nobody else a way in. A file older than an hour, or with a code
 * shorter than `MINIMUM_CODE_LENGTH`, does nothing, so a forgotten one is
 * harmless; using it deletes it.
 */
final readonly class Recovery
{
    /** How long the file opens recovery after it was written, in seconds. */
    public const int LIFETIME = 3600;

    /** The fewest characters the file's code may have. */
    public const int MINIMUM_CODE_LENGTH = 16;

    public function __construct(
        private string $file,
        private UserRepository $users,
        private SessionStore $sessions,
        private AgentConnections $agents,
        private SignInLimit $limit,
        private Clock $clock,
    ) {}

    /**
     * Whether the file is there, was written within the last hour, and
     * holds a code long enough.
     */
    public function open(): bool
    {
        return $this->code() !== null;
    }

    /**
     * Gives the administrator `$password` when `$code` is the file's, ends
     * their sessions, deletes the file, and returns them; null when
     * recovery is not open or there is no active administrator.
     *
     * @throws ValidationFailed `code: invalid`, or `password` codes
     */
    public function recover(mixed $code, mixed $password): ?User
    {
        $expected = $this->code();

        if ($expected === null) {
            return null;
        }

        if (! is_string($code) || ! hash_equals($expected, trim($code))) {
            throw new ValidationFailed(['code' => 'invalid']);
        }

        $violation = PasswordRules::violation($password);

        if ($violation !== null || ! is_string($password)) {
            throw new ValidationFailed(['password' => $violation ?? 'invalid']);
        }

        $administrator = $this->limit->soleAdministrator();

        // Claiming the file first lets only one of two requests made at the same moment through.
        $claimed = $this->file . '.' . bin2hex(random_bytes(8));

        if ($administrator === null || ! @rename($this->file, $claimed)) {
            return null;
        }

        unlink($claimed);
        $this->users->setPassword($administrator->id, $password);
        $this->sessions->endAll($administrator->id);
        $this->agents->revokeFor($administrator->id);

        return $administrator;
    }

    /**
     * The file's code, without surrounding spaces and line breaks, while it
     * opens recovery; null otherwise.
     */
    private function code(): ?string
    {
        clearstatcache(true, $this->file);
        $written = is_file($this->file) ? filemtime($this->file) : false;

        if ($written === false || $this->clock->now()->getTimestamp() - $written >= self::LIFETIME) {
            return null;
        }

        $code = trim((string) file_get_contents($this->file));

        return mb_strlen($code) >= self::MINIMUM_CODE_LENGTH ? $code : null;
    }
}
