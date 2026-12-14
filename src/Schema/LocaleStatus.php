<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * Whether sites can read a language. A hidden language is being prepared:
 * editors translate it, and only preview tokens read it from the Content
 * API. The primary language is always public.
 */
enum LocaleStatus: string
{
    case Public = 'public';
    case Hidden = 'hidden';
}
