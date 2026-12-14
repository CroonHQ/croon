<?php

declare(strict_types=1);

namespace Croon\Update;

/**
 * What installing a release changes in the installation's code: files it
 * replaces with other contents, files it adds, and files of the installed
 * version it removes. Files whose contents stay the same are left alone.
 * `kept` lists the rule files (`RuleFiles`) the release ships other rules
 * for but the site's owner edited: the update leaves them as they are.
 */
final readonly class SwapPlan
{
    /**
     * @param  list<string>  $changed
     * @param  list<string>  $added
     * @param  list<string>  $removed
     * @param  list<string>  $kept
     */
    public function __construct(
        public array $changed,
        public array $added,
        public array $removed,
        public array $kept,
    ) {}

    /**
     * @return array{changed: int, added: int, removed: int, kept: list<string>}
     */
    public function summary(): array
    {
        return ['changed' => count($this->changed), 'added' => count($this->added), 'removed' => count($this->removed), 'kept' => $this->kept];
    }
}
