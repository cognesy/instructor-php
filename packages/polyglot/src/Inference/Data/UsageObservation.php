<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Data;

use InvalidArgumentException;

/** Explicitly reported SDK-category counters. Absent keys are unknown, not zero. */
final readonly class UsageObservation
{
    private const FIELDS = ['inputTokens', 'outputTokens', 'cacheWriteTokens', 'cacheReadTokens', 'reasoningTokens'];

    /** @param array<string, int> $counts */
    public function __construct(private array $counts) {
        foreach ($counts as $name => $count) {
            if (!in_array($name, self::FIELDS, true) || !is_int($count) || $count < 0) {
                throw new InvalidArgumentException('Invalid reported usage counter.');
            }
        }
    }

    /** @return array<string, int> */
    public function toArray(): array {
        return $this->counts;
    }

    /** @param array<string, int|null> $counts */
    public static function fromNullable(array $counts): self {
        return new self(array_filter($counts, static fn($count): bool => $count !== null));
    }

    /** Mutable legacy counters cannot retain provenance after being overwritten. */
    public function matching(InferenceUsage $usage): self {
        $values = [
            'inputTokens' => $usage->inputTokens,
            'outputTokens' => $usage->outputTokens,
            'cacheWriteTokens' => $usage->cacheWriteTokens,
            'cacheReadTokens' => $usage->cacheReadTokens,
            'reasoningTokens' => $usage->reasoningTokens,
        ];
        return new self(array_filter($this->counts,
            static fn(int $count, string $name): bool => ($values[$name] ?? null) === $count,
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /** Independent observations: both sides must report a counter to know its sum. */
    public function plus(self $other): self {
        $counts = [];
        foreach (array_intersect_key($this->counts, $other->counts) as $name => $count) {
            $sum = $count + $other->counts[$name];
            if (!is_int($sum)) {
                throw new InvalidArgumentException('Reported usage counter overflow.');
            }
            $counts[$name] = $sum;
        }
        return new self($counts);
    }

    /** Partial cumulative stream snapshots may report different counters. */
    public function cumulative(self $other): self {
        $counts = $this->counts;
        foreach ($other->counts as $name => $count) {
            $counts[$name] = max($counts[$name] ?? 0, $count);
        }
        return new self($counts);
    }
}
