<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\Access;
use Croon\Auth\ContentScope;
use Croon\Auth\Permission;

/**
 * The built-in roles, which reach every model and language and never
 * change. Admin: everything, including people, roles, and project settings.
 * Developer: structure, migrations, seeders, API, agents, content, and
 * schema and content packages, to try and move what they build.
 * Editor: content, media, translations, publishing. Both may run the
 * site's deploys (deploy the site), not set them up, and use AI where a
 * package offers it, as both edit content. Admins add custom
 * roles for narrower access (`CustomRole`).
 */
enum Role: string
{
    case Admin = 'admin';
    case Developer = 'developer';
    case Editor = 'editor';

    /**
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::Admin => Permission::cases(),
            self::Developer => [Permission::ManageTokens, Permission::ViewOperationLog, Permission::ManageSchema, Permission::ManageContent, Permission::ManageForms, Permission::ManageMedia, Permission::EditProjectNote, Permission::UseAi, Permission::TriggerDeploys],
            self::Editor => [Permission::ManageContent, Permission::ManageForms, Permission::ManageMedia, Permission::UseAi, Permission::TriggerDeploys],
        };
    }

    public function access(): Access
    {
        return new Access($this->permissions(), ContentScope::everything());
    }

    /**
     * The role's name in English, for clients that do not translate it.
     */
    public function label(): string
    {
        return ucfirst($this->value);
    }

    /**
     * What the role is for, in English, for clients that do not translate it.
     */
    public function description(): string
    {
        return match ($this) {
            self::Admin => 'Runs the installation: everything a developer does, plus people and roles, project settings, email, webhooks, backups, complete packages, and updates.',
            self::Developer => 'Builds the project: models, languages, and structure changes, content, media, and form submissions, schema and content packages, API tokens, the operation log, and deploying the site. No people, settings, backups, or updates.',
            self::Editor => 'Writes the content: records of every model, in every language, media, form submissions, and deploying the site. No models, tokens, or settings.',
        };
    }
}
