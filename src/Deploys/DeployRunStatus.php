<?php

declare(strict_types=1);

namespace Croon\Deploys;

/**
 * Where a deploy's latest run stands, as far as Croon can tell. From its
 * build hook, which only answers that it received the call: `Sent`, due or
 * being sent; `Received`, the hook answered 2xx; `Failed`, the last
 * attempt got no 2xx answer (it may still be retried). From what the
 * site's build reports, once it does: `Building`, `Deployed`, or
 * `BuildFailed`.
 */
enum DeployRunStatus: string
{
    case Sent = 'sent';
    case Received = 'received';
    case Failed = 'failed';
    case Building = 'building';
    case Deployed = 'deployed';
    case BuildFailed = 'build_failed';
}
