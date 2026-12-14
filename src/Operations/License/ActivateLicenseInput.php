<?php

declare(strict_types=1);

namespace Croon\Operations\License;

use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * The Pro key `license.activate` takes: letters, digits, and dashes, as
 * the license service issues them, long enough that its last four
 * characters never give it away.
 */
final readonly class ActivateLicenseInput
{
    public const int MIN_LENGTH = 12;

    public const int MAX_LENGTH = 100;

    public function __construct(public string $key) {}

    /**
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed `key: required`, `too_long`, or `invalid`
     */
    public static function parse(array $input): self
    {
        $reader = new Input($input);
        $key = $reader->text('key', self::MAX_LENGTH);
        $reader->validate();

        if (strlen($key) < self::MIN_LENGTH || preg_match('/^[A-Za-z0-9-]+$/D', $key) !== 1) {
            throw new ValidationFailed(['key' => 'invalid']);
        }

        return new self($key);
    }
}
