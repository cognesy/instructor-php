<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Exceptions;

use RuntimeException;

/**
 * Thrown when an inference is cancelled through CanSignalInferenceCancellation. Deliberately
 * not a ProviderException: the retry policy never retries it.
 */
final class InferenceCancelledException extends RuntimeException
{
    public function __construct(
        public readonly string $reason = 'cancelled',
    ) {
        parent::__construct("Inference cancelled: {$reason}");
    }
}
