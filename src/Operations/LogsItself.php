<?php

declare(strict_types=1);

namespace Croon\Operations;

/**
 * An operation that changes data but logs its own entries, because most of
 * its runs are routine: `jobs.run` processes one batch of many, and logs
 * only the batch that ends its job. The engine logs neither its successes
 * nor its conflicts and other refusals (a client asking again for a job
 * that moved on or does not exist), only permission denials (`forbidden`,
 * `read_only`) and unexpected failures. `account.preferences.update`
 * logs nothing more: a person's own preferences change nothing others see,
 * and are not theirs to audit.
 */
interface LogsItself extends Operation {}
