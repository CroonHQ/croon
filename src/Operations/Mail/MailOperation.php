<?php

declare(strict_types=1);

namespace Croon\Operations\Mail;

use Croon\Auth\Permission;
use Croon\Mail\MailSettings;
use Croon\Mail\MailSettingsRepository;
use Croon\Operations\Operation;
use Croon\Project\ProjectSettingsRepository;

/**
 * Base of the operations on the mail settings. They decide where email
 * goes and which address links in it point to, so they need the project
 * permission: admins only.
 */
abstract readonly class MailOperation implements Operation
{
    public function __construct(
        protected MailSettingsRepository $settings,
        protected ProjectSettingsRepository $project,
    ) {}

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    /**
     * The settings, the sender used for what is left empty, and whether
     * people can ask for a password reset email with them.
     *
     * @return array{mail: array<string, mixed>, defaults: array{fromAddress: string|null, fromName: string}, passwordReset: bool}
     */
    protected function answer(MailSettings $settings): array
    {
        return [
            'mail' => $settings->toArray(),
            'defaults' => ['fromAddress' => $settings->defaultFromAddress(), 'fromName' => $this->project->get()->name],
            'passwordReset' => $settings->resetAvailable(),
        ];
    }
}
