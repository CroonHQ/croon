<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Auth\Access;
use Croon\Auth\Permission;

/**
 * The three kinds of export package: `project`, the structure and the
 * non-sensitive project settings (what a repository holds, for those who
 * work without git); `content`, records and the media library, to bring
 * production content to another installation; and `complete`, both, with
 * people and secrets when the admin opts in.
 *
 * Who handles each type: a project package, those who manage the schema
 * (importing its project settings also needs the project permission); a
 * content package, those who also manage content and media and reach every
 * model and language, so it never holds records they could not read; a
 * complete package, admins only, and nobody else even learns of one.
 */
enum PackageType: string
{
    case Project = 'project';
    case Content = 'content';
    case Complete = 'complete';

    public function hasProject(): bool
    {
        return $this !== self::Content;
    }

    public function hasContent(): bool
    {
        return $this !== self::Project;
    }

    /**
     * Whether `$access` may learn that packages of this type exist: a
     * complete package holds people and secrets, so only admins see one.
     */
    public function visibleTo(Access $access): bool
    {
        return $this !== self::Complete || $access->permits(Permission::ManageProject);
    }

    /**
     * Whether `$access` may make, download, inspect, import, or delete
     * packages of this type.
     */
    public function handledBy(Access $access): bool
    {
        return match ($this) {
            self::Project => $access->permits(Permission::ManageSchema),
            self::Content => $access->permits(Permission::ManageSchema) && $access->permits(Permission::ManageMedia) && $access->reachesAllContent(),
            self::Complete => $access->permits(Permission::ManageProject),
        };
    }
}
