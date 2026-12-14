<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Extension\AnswersTooLarge;
use Croon\Extension\Extension;
use Croon\Extension\PublicAnswer;
use Croon\Extension\PublicRequest;
use Croon\Extension\PublicServices;
use Croon\Extension\Registry;

/**
 * A package whose endpoint, `/api/large`, answers a body PHP refused for
 * its size itself, with the path, the fields refused, and what PHP kept.
 */
final class LargeBodyPackage implements AnswersTooLarge, Extension
{
    public function register(Registry $registry): void
    {
        $registry->addPublicEndpoint('large', $this);
    }

    public function handle(PublicRequest $request, PublicServices $services): PublicAnswer
    {
        return PublicAnswer::json(['handled' => count($request->files)]);
    }

    public function tooLarge(PublicRequest $request, array $refused, PublicServices $services): PublicAnswer
    {
        return PublicAnswer::json(['path' => $request->path, 'refused' => $refused, 'fields' => $request->fields], 422);
    }
}
