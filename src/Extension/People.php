<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Auth\Access;
use Croon\Auth\Actor;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Roles\RoleInput;
use Croon\Validation\ValidationFailed;

/**
 * What a team does with people and custom roles: Croon Pro's operations
 * (`users.invite`, `roles.create`, …) run these, while Croon keeps the
 * rules, the data, and enforcing every role, so a role never gains access
 * when Pro is missing. Every method that adds access refuses with
 * `team_required` while there is no team (`TeamAccess`). Each answers as
 * its operation does (see https://croon.dev/docs/roles › People and Custom roles).
 * Part of the extension contract (see https://croon.dev/docs/extensions).
 */
interface People
{
    /**
     * Adds an invited person and issues their invitation link.
     *
     * @return array{user: array<string, mixed>, link: array<string, mixed>}
     *
     * @throws ValidationFailed `email: taken`, `role: unknown`
     * @throws OperationConflict `team_required`
     */
    public function invite(string $email, string $name, string $role): array;

    /**
     * A new invitation link for someone who has not accepted yet.
     *
     * @return array{user: array<string, mixed>, link: array<string, mixed>}
     *
     * @throws ResourceNotFound
     * @throws OperationConflict `not_invited`, `team_required`
     */
    public function reinvite(string $id): array;

    /**
     * A link for an active person to choose a new password.
     *
     * @return array{user: array<string, mixed>, link: array<string, mixed>}
     *
     * @throws ResourceNotFound
     * @throws OperationConflict `invited`, `deactivated`, `team_required`
     */
    public function resetLink(string $id): array;

    /**
     * Gives a person another role.
     *
     * @return array{user: array<string, mixed>}
     *
     * @throws ResourceNotFound
     * @throws ValidationFailed `role: unknown`
     * @throws OperationConflict `last_admin`, `team_required`
     */
    public function changeRole(string $id, string $role): array;

    /**
     * Stops a person from signing in.
     *
     * @return array{user: array<string, mixed>}
     *
     * @throws ResourceNotFound
     * @throws OperationDenied `own_account`
     * @throws OperationConflict `last_admin`
     */
    public function deactivate(string $id, Actor $by): array;

    /**
     * Lets a deactivated person back in.
     *
     * @return array{user: array<string, mixed>}
     *
     * @throws ResourceNotFound
     * @throws OperationConflict `team_required`
     */
    public function reactivate(string $id): array;

    /**
     * Creates a custom role, described for `$viewer`.
     *
     * @return array{role: array<string, mixed>}
     *
     * @throws ValidationFailed
     * @throws OperationConflict `team_required`
     */
    public function createRole(RoleInput $input, Access $viewer): array;

    /**
     * Changes the custom role `$input->id`, described for `$viewer`.
     *
     * @return array{role: array<string, mixed>}
     *
     * @throws ResourceNotFound for built-in roles too, which never change
     * @throws ValidationFailed
     * @throws OperationConflict `team_required`
     */
    public function updateRole(RoleInput $input, Access $viewer): array;

    /**
     * Deletes a custom role nobody uses.
     *
     * @throws ResourceNotFound
     * @throws OperationConflict `in_use`
     */
    public function deleteRole(string $id): void;
}
