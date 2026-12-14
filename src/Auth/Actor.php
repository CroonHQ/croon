<?php

declare(strict_types=1);

namespace Croon\Auth;

use Croon\Users\User;

/**
 * The identity behind a request, whether a person or an agent. Operations
 * see only this, so both are validated, authorized, and logged the same way.
 */
final readonly class Actor
{
    /** What the system actor is recorded as; no person or token has it. */
    public const string SYSTEM_ID = 'system';

    /**
     * @param  string  $role  ID of a built-in role (`admin`) or of a custom one
     * @param  string|null  $session  hash of the panel session a person signed in with
     * @param  DestructiveCalls|null  $destructive  what an API token does with destructive operations; null for people, who are never held
     * @param  string|null  $creatorRole  for an API token or a connected agent, the current role of the active person who created it; null for people
     */
    private function __construct(
        public ActorType $type,
        public string $id,
        public string $name,
        public ?string $email,
        public string $role,
        public bool $readOnly,
        public Access $access,
        public ?string $session,
        public ?DestructiveCalls $destructive = null,
        public ?string $creatorRole = null,
    ) {}

    public static function user(User $user, Access $access, ?string $session = null): self
    {
        return new self(ActorType::User, $user->id, $user->name, $user->email, $user->role, false, $access, $session);
    }

    /**
     * @param  Access  $access  the token's role limited by the current role of the person who created it
     * @param  string  $creatorRole  that person's current role, for rules that ask more of both, such as Pro's on code
     */
    public static function token(ApiToken $token, Access $access, string $creatorRole): self
    {
        return new self(ActorType::Token, $token->id, $token->name, null, $token->role, $token->readOnly, $access, null, $token->destructive, $creatorRole);
    }

    /**
     * The scheduler acting on behalf of `$planner`, the person or token
     * who planned a publication: with their ID, name, and current access,
     * so what it does is checked and recorded as theirs would be, and the
     * operation log tells it apart.
     */
    public static function scheduler(self $planner): self
    {
        return new self(ActorType::Scheduler, $planner->id, $planner->name, $planner->email, $planner->role, $planner->readOnly, $planner->access, null, null, $planner->creatorRole);
    }

    /**
     * The installation itself, for what nobody signed in does, such as a
     * form's submission sent from a site: no person and no token, with
     * no permissions, recorded under `SYSTEM_ID`, which names nobody, so
     * what it creates has no creator to show.
     */
    public static function system(): self
    {
        return new self(ActorType::System, self::SYSTEM_ID, 'Croon', null, '', true, Access::none(), null);
    }

    public function can(Permission $permission): bool
    {
        return $this->access->permits($permission);
    }

    /**
     * @return array{type: string, id: string, name: string, email: string|null, role: string, readOnly: bool, permissions: list<string>, scope: array{models: list<array{modelId: string, actions: list<string>}>|null, locales: list<string>|null}}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'readOnly' => $this->readOnly,
            'permissions' => $this->access->permissionNames(),
            'scope' => $this->access->scope->toArray(),
        ];
    }
}
