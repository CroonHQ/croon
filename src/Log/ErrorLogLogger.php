<?php

declare(strict_types=1);

namespace Croon\Log;

use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * Writes log entries through PHP's `error_log`, the one log destination every
 * shared host provides and exposes in its control panel.
 */
final class ErrorLogLogger extends AbstractLogger
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $exception = $context['exception'] ?? null;
        $entry = sprintf('[Croon] %s: %s', is_string($level) ? strtoupper($level) : 'LOG', $message);

        if ($exception instanceof Throwable) {
            $entry .= PHP_EOL . $exception;
        }

        error_log($entry);
    }
}
