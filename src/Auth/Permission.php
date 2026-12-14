<?php

declare(strict_types=1);

namespace Croon\Auth;

/**
 * What an operation requires. Roles grant permissions; operations declare the
 * one they need, and the engine checks it on the server.
 */
enum Permission: string
{
    case ManageTokens = 'tokens.manage';
    case ViewOperationLog = 'operations.view';
    case ManageSchema = 'schema.manage';
    case ManageContent = 'content.manage';

    /**
     * Reading and deleting what visitors send with forms, apart from the
     * content: whoever reads contact messages need not edit the site, nor
     * editors read personal data. Within the role's forms scope.
     */
    case ManageForms = 'forms.manage';

    /** Uploading, describing, replacing, and deleting the media library's assets. */
    case ManageMedia = 'media.manage';

    /** Project settings: with people, what sets admins apart from developers. */
    case ManageProject = 'project.manage';

    /** The project's note to its team on the dashboard: admins and developers. */
    case EditProjectNote = 'project.note';

    /**
     * Using AI where a package offers it (Pro's AI, on the customer's own
     * key), for people and agents alike: the package checks it on every
     * call. Without such a package it grants nothing.
     */
    case UseAi = 'ai.use';

    /** Running the site's deploys (rebuilding it); configuring them needs `project.manage`. */
    case TriggerDeploys = 'deploys.trigger';

    /** People, their roles, and custom roles: admins only. */
    case ManageUsers = 'users.manage';

    /**
     * Whether a custom role may grant it. People and project settings stay
     * with the built-in Admin role, so a custom role can never manage the
     * roles that limit it.
     */
    public function grantableByCustomRoles(): bool
    {
        return $this !== self::ManageUsers && $this !== self::ManageProject;
    }
}
