<?php

declare(strict_types=1);

namespace Croon\Operations;

/**
 * An operation whose input has members an agent should not leave at the
 * admin API's defaults, which suit the panel: a write that answers the
 * whole record in every language, or a read of every version, costs an
 * agent its context on a long record. The MCP server adds these members
 * to a call that leaves them out, so an agent gets lean answers unless it
 * asks for more; the panel and other clients of the admin API keep the
 * defaults, and the operation checks the input as it checks any other.
 */
interface AgentDefaults extends Operation
{
    /**
     * Input members, by name, that an agent's call gets when it leaves
     * them out.
     *
     * @return array<string, mixed>
     */
    public function agentDefaults(): array;
}
