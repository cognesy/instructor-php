<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Data;

/** Bounded SDK-attempt accounting snapshot; retains no request, response, error or credential objects. */
final readonly class InferenceUsageReport
{
    private function __construct(
        public int $startedAttempts,
        public int $completedResponses,
        public bool $finalized,
        public UsageObservation $observation,
    ) {}

    public static function fromExecution(InferenceExecution $execution): self {
        $attempts = $execution->attempts()->all();
        $current = $execution->currentAttempt();
        $last = $execution->attempts()->last();
        if ($current !== null && ($last === null || !$current->id->equals($last->id))) {
            $attempts[] = $current;
        }
        $observation = null;
        $completed = 0;
        foreach ($attempts as $attempt) {
            $response = $attempt->response();
            $known = new UsageObservation([]);
            if ($attempt->isFinalized() && $response !== null && !$response->isPartial()) {
                ++$completed;
                $known = $response->usage()->observation();
            }
            $observation = $observation?->plus($known) ?? $known;
        }
        return new self(count($attempts), $completed, $execution->isFinalized(), $observation ?? new UsageObservation([]));
    }
}
