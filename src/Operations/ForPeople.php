<?php

declare(strict_types=1);

namespace Croon\Operations;

/**
 * Marks an operation only a signed-in person runs, whatever their role:
 * their own account, the people and roles of the project, the tokens and
 * connections that let something else act. An API token or a connected
 * agent is refused with `users_only`, and is not told of the operation
 * when it asks which ones it may run, so agents are not offered tools
 * they can never use.
 */
interface ForPeople extends Operation {}
