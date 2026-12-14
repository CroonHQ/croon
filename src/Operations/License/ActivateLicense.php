<?php

declare(strict_types=1);

namespace Croon\Operations\License;

use Croon\License\LicenseFailed;
use Croon\License\ProLicense;
use Croon\Operations\Description;
use Croon\Operations\MasksLoggedInput;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Update\ProChecker;
use Croon\Validation\ValidationFailed;

/**
 * Activates a Pro key (`key`) with the license service for the domain
 * the request reached, and keeps it with its token, replacing any key
 * kept before. A key the service refuses is a validation error on `key`
 * with its code (`invalid_key`, `domains_full`, ...); a service that does
 * not answer, a conflict (`license_unreachable`, `license_unavailable`).
 * Either way the key kept before stays. A new key forgets the last check
 * for Pro, made for the key before. The operation log never keeps the
 * key. Answers as `license.get`.
 */
final readonly class ActivateLicense extends LicenseOperation implements MasksLoggedInput
{
    public function __construct(
        ProLicense $license,
        private ?string $host,
        private ProChecker $pro,
    ) {
        parent::__construct($license);
    }

    public function name(): string
    {
        return 'license.activate';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Activates a Croon Pro key for this domain with the license service and keeps it, replacing the key kept before. A refused key fails on `key` with the service\'s code (`invalid_key`, `domains_full`, ...); an unreachable service with `license_unreachable` or `license_unavailable`. Returns what `license.get` does.',
            Shape::object([
                'key' => Shape::string('The Croon Pro license key.', maxLength: ActivateLicenseInput::MAX_LENGTH),
            ]),
        );
    }

    public function parse(array $input): ActivateLicenseInput
    {
        return ActivateLicenseInput::parse($input);
    }

    public function loggedInput(array $input): array
    {
        if (array_key_exists('key', $input)) {
            $input['key'] = '[redacted]';
        }

        return $input;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ActivateLicenseInput);

        try {
            $license = $this->license->activate($input->key, $this->host, $context->now);
            $this->pro->forget();

            return self::answer($license);
        } catch (LicenseFailed $failure) {
            if ($failure->refused) {
                throw new ValidationFailed(['key' => $failure->reason]);
            }

            throw new OperationConflict('license_' . $failure->reason);
        }
    }
}
