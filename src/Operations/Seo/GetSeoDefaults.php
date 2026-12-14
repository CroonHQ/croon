<?php

declare(strict_types=1);

namespace Croon\Operations\Seo;

use Croon\Auth\Permission;
use Croon\Config\Environment;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Seo\SeoDefaultsEditor;

/**
 * The project's SEO defaults for any signed-in actor, since the record
 * editor previews pages with them: `defaults` as stored, and `noIndex`,
 * whether search engines keep the site out of their results now (as set,
 * or by the environment), with the `environment`.
 */
final readonly class GetSeoDefaults implements Operation
{
    public function __construct(
        private SeoDefaultsEditor $seo,
        private Environment $environment,
    ) {}

    public function name(): string
    {
        return 'seo.defaults.get';
    }

    public function permission(): ?Permission
    {
        return null;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns the project\'s SEO defaults, whether search engines are kept out of the site now (`noIndex`), and the environment.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return SeoDefaultsAnswer::of($this->seo->get(), $this->environment);
    }
}
