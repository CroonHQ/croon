<?php

declare(strict_types=1);

namespace Croon\Extension;

use RuntimeException;

/**
 * An email of `ExtensionMail` could not be handed over for delivery:
 * email is off, an address is not one, or the server refused it. The
 * message says why, for admins, never for whoever caused the email. Part
 * of the extension contract (see https://croon.dev/docs/extensions).
 */
final class MailFailed extends RuntimeException {}
