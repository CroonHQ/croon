<?php

declare(strict_types=1);

namespace Croon\Auth;

use Croon\OAuth\AgentConnections;
use Croon\Support\Clock;
use Croon\Users\Roles;
use Croon\Users\SignInLimit;
use Croon\Users\User;
use Croon\Users\UserRepository;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;

/**
 * Identifies the actor of a request: an API token when the request has an
 * Authorization header, or else the panel session cookie. A request with an
 * Authorization header never falls back to the cookie, so the same-origin
 * check of cookie requests cannot be skipped by adding an unrelated header.
 *
 * Access comes from the current role on every request. A token acts with
 * its own role limited by the current role of the person who created it,
 * and stops working while that person is not active. A person the
 * `SignInLimit` suspends is not an actor, nor are the agents they connected
 * by signing in; the API tokens they created keep working.
 */
final readonly class Authenticator
{
    public const string SESSION_COOKIE = 'croon_session';

    public function __construct(
        private SessionStore $sessions,
        private ApiTokenRepository $tokens,
        private UserRepository $users,
        private Roles $roles,
        private AgentConnections $connections,
        private Clock $clock,
        private SignInLimit $limit,
    ) {}

    public function authenticate(Request $request): ?Actor
    {
        if ($request->headers->has('Authorization')) {
            $authorization = $request->headers->get('Authorization') ?? '';
            $token = preg_match('/^Bearer\s+(\S+)$/i', $authorization, $match) === 1
                ? $this->tokens->resolve($match[1])
                : null;

            return $token === null ? null : $this->tokenActor($token, standing: true);
        }

        $secret = $request->cookies->get(self::SESSION_COOKIE);

        if (! is_string($secret) || $secret === '') {
            return null;
        }

        $user = $this->sessions->resolve($secret);

        return $user === null || $this->limit->suspends($user) ? null : $this->person($user, SecretToken::hash($secret));
    }

    /**
     * The actor of a person, with the access of their current role.
     *
     * @param  string|null  $session  hash of the session they act through
     */
    public function person(User $user, ?string $session = null): Actor
    {
        return Actor::user($user, $this->access($user->role), $session);
    }

    /**
     * The actor a person or a token acts as now, by ID, as a request of
     * theirs would: null for a person who is not active or is suspended,
     * or a token that was revoked or whose creator is not active (or, for
     * an agent connected by signing in, is suspended). Credentials issued for
     * an actor earlier, such as preview credentials, resolve through this.
     * The scheduler is never one: it acts for a person or token. An
     * agent connected by signing in is a token here, under its
     * connection's ID.
     */
    public function actor(ActorType $type, string $id): ?Actor
    {
        return $this->resolve($type, $id, standing: false);
    }

    /**
     * The actor a schedule runs for, as `actor()` but for a person the
     * `SignInLimit` suspends, whose scheduled publications keep running.
     */
    public function planner(ActorType $type, string $id): ?Actor
    {
        return $this->resolve($type, $id, standing: true);
    }

    /**
     * The actor behind an access token of an agent connected by signing
     * in: it acts as an API token of the person who connected it, with
     * the role they chose within their current one. Null when the token
     * is not one, lapsed, or its person is no longer active. These tokens
     * are for the MCP endpoint only, which is where this is asked.
     */
    public function connected(string $accessToken, DateTimeImmutable $now): ?Actor
    {
        $connection = $this->connections->byAccessToken($accessToken, $now);

        return $connection === null ? null : $this->tokenActor($connection->asToken(), standing: false);
    }

    /**
     * Whether the request authenticates with the session cookie, which a
     * browser attaches by itself; such requests need a same-origin check.
     */
    public static function usesSessionCookie(Request $request): bool
    {
        return ! $request->headers->has('Authorization') && $request->cookies->has(self::SESSION_COOKIE);
    }

    /**
     * @param  bool  $standing  whether a suspended person counts, as for what they set up to run without them
     */
    private function resolve(ActorType $type, string $id, bool $standing): ?Actor
    {
        if ($type === ActorType::Token) {
            $token = $this->tokens->find($id);

            if ($token !== null) {
                return $this->tokenActor($token, standing: true);
            }

            $connection = $this->connections->find($id, $this->clock->now());

            return $connection === null ? null : $this->tokenActor($connection->asToken(), standing: false);
        }

        $user = $type === ActorType::User ? $this->users->find($id) : null;

        if ($user?->isActive() !== true || (! $standing && $this->limit->suspends($user))) {
            return null;
        }

        return $this->person($user);
    }

    /**
     * @param  bool  $standing  whether the token keeps working while its creator is suspended: an API token does, an agent connected by signing in does not
     */
    private function tokenActor(ApiToken $token, bool $standing): ?Actor
    {
        $creator = $this->users->find($token->createdBy);

        if ($creator?->isActive() !== true || (! $standing && $this->limit->suspends($creator))) {
            return null;
        }

        return Actor::token($token, $this->access($token->role)->intersect($this->access($creator->role)), $creator->role);
    }

    private function access(string $role): Access
    {
        return $this->roles->access($role) ?? Access::none();
    }
}
