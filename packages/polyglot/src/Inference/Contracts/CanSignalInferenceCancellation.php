<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Contracts;

/**
 * Cooperative cancellation for an in-flight inference. Checked before a request is sent and
 * between streamed deltas; a cancelled stream releases its HTTP stream and throws
 * InferenceCancelledException, which is never retried.
 */
interface CanSignalInferenceCancellation
{
    public function isCancellationRequested(): bool;

    public function reason(): string;
}
