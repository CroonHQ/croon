<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * A public endpoint that answers a form or multipart body PHP refused for
 * its size itself, such as Pro's forms, which tell the visitor which file
 * is too large. Without it the core answers 413. Part of the extension
 * contract (see https://croon.dev/docs/extensions).
 */
interface AnswersTooLarge extends PublicEndpoint
{
    /**
     * Answers a request whose `fields` and `files` are what PHP kept.
     * `$refused` names the form fields with a file over
     * `upload_max_filesize`; it is empty, as are `fields` and `files`, when
     * the whole body is over the limit (`post_max_size`), since nothing
     * then tells what it held.
     *
     * @param  list<string>  $refused
     */
    public function tooLarge(PublicRequest $request, array $refused, PublicServices $services): PublicAnswer;
}
