<?php

declare(strict_types=1);

namespace Croon\Operations\License;

use Croon\Auth\Permission;
use Croon\License\License;
use Croon\License\ProLicense;
use Croon\Operations\Operation;

/**
 * Base of the operations on the Pro key. The key pays for Pro and
 * downloads it, so they need the project permission: admins only.
 */
abstract readonly class LicenseOperation implements Operation
{
    public function __construct(protected ProLicense $license) {}

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    /**
     * @return array{license: array<string, mixed>|null}
     */
    protected static function answer(?License $license): array
    {
        return ['license' => $license?->present()];
    }
}
