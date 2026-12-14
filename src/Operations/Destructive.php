<?php

declare(strict_types=1);

namespace Croon\Operations;

/**
 * Marks an operation whose effect cannot be undone: it deletes or rewrites
 * what the installation holds, or takes access away. Outside development,
 * an API token runs one as its `destructive` setting says: by default,
 * only once the person the agent works for confirmed that very call
 * (`Croon\Safeguards\DestructiveGate`). People run it as any other.
 */
interface Destructive extends Operation
{
    /**
     * What the call would do, in words that follow "wants to", for the
     * person asked to confirm it: `delete the record “Ada Lovelace”
     * (Authors)`. It names the thing as the panel does, by its title,
     * label, or name, never only by its ID. It looks no further than the
     * actor may: what `execute()` would hide or refuse them, it hides or
     * refuses too.
     *
     * @param  object  $input  the object `parse()` returned
     *
     * @throws ResourceNotFound when what the call names does not exist
     * @throws OperationDenied when the actor may not touch it
     */
    public function consequence(object $input, OperationContext $context): string;
}
