<?php

declare(strict_types=1);

namespace Croon\Http;

use Croon\Auth\Authenticator;
use Croon\Auth\SessionStore;
use DateInterval;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * The panel session cookie: unreadable by scripts, sent only to this
 * installation's path and never from other sites, and secure on HTTPS.
 */
final class SessionCookie
{
    public static function create(Request $request, string $secret, DateTimeImmutable $now): Cookie
    {
        return self::cookie($request, $secret, $now->add(new DateInterval(SessionStore::IDLE_LIFETIME)));
    }

    public static function clear(Request $request): Cookie
    {
        return self::cookie($request, '', new DateTimeImmutable('@1'));
    }

    private static function cookie(Request $request, string $value, DateTimeImmutable $expires): Cookie
    {
        return Cookie::create(
            name: Authenticator::SESSION_COOKIE,
            value: $value,
            expire: $expires,
            path: $request->getBasePath() . '/',
            secure: $request->isSecure(),
            httpOnly: true,
            sameSite: Cookie::SAMESITE_STRICT,
        );
    }
}
