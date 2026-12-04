<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Cancellation;

use Cognesy\Polyglot\Inference\Contracts\CanSignalInferenceCancellation;
use Override;

/**
 * In-memory cancellation token. Mutable on purpose: the owner of an inference (a worker, a
 * request handler) keeps a reference and calls cancel() from elsewhere, e.g. another fiber.
 */
final class InferenceCancellationToken implements CanSignalInferenceCancellation
{
    private bool $cancelled = false;
    private string $reason = '';

    public function cancel(string $reason = 'cancelled'): void {
        $this->cancelled = true;
        $this->reason = $reason;
    }

    #[Override]
    public function isCancellationRequested(): bool {
        return $this->cancelled;
    }

    #[Override]
    public function reason(): string {
        return $this->reason;
    }
}
