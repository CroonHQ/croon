<?php

declare(strict_types=1);

namespace Croon\Config;

/**
 * Where an installation runs: a developer's copy, a preview of the site, or
 * the live site. It names the installation in the panel; whether the schema
 * can change is decided separately by `SchemaEditing`.
 */
enum Environment: string
{
    case Development = 'development';
    case Staging = 'staging';
    case Production = 'production';
}
