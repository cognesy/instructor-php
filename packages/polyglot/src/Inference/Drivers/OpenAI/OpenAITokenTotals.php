<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Drivers\OpenAI;

use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Data\UsageObservation;

/**
 * OpenAI-style APIs count cached tokens inside the prompt total and reasoning tokens
 * inside the completion total. InferenceUsage counters do not overlap, so the detail
 * counts are taken out of the totals they belong to.
 */
final readonly class OpenAITokenTotals
{
    private function __construct(
        private ?int $prompt,
        private ?int $completion,
        private ?int $cached,
        private ?int $reasoning,
        private ?int $total,
    ) {}

    public static function fromReported(
        mixed $prompt,
        mixed $completion,
        mixed $cached,
        mixed $reasoning,
        mixed $total,
    ): self {
        return new self(
            prompt: self::count($prompt),
            completion: self::count($completion),
            cached: self::count($cached),
            reasoning: self::count($reasoning),
            total: self::count($total),
        );
    }

    public function toUsage(): InferenceUsage {
        $input = self::without($this->prompt, $this->cached);
        $output = match (true) {
            $this->reportsReasoningSeparately() => $this->completion,
            default => self::without($this->completion, $this->reasoning),
        };

        return new InferenceUsage(
            inputTokens: $input ?? 0,
            outputTokens: $output ?? 0,
            cacheWriteTokens: 0,
            cacheReadTokens: $this->cached ?? 0,
            reasoningTokens: $this->reasoning ?? 0,
            observation: UsageObservation::fromNullable([
                'inputTokens' => $input,
                'outputTokens' => $output,
                'cacheReadTokens' => $this->cached,
                'reasoningTokens' => $this->reasoning,
            ]),
        );
    }

    // INTERNAL ///////////////////////////////////////////////////////////

    /** Some compatible providers report reasoning beside the completion total; their grand total shows it. */
    private function reportsReasoningSeparately(): bool {
        $reasoning = $this->reasoning ?? 0;
        return $reasoning > 0
            && $this->total === ($this->prompt ?? 0) + ($this->completion ?? 0) + $reasoning;
    }

    /** A part larger than its whole cannot have been counted inside it. */
    private static function without(?int $whole, ?int $part): ?int {
        return match (true) {
            $whole === null => null,
            $part === null, $part > $whole => $whole,
            default => $whole - $part,
        };
    }

    private static function count(mixed $value): ?int {
        return match (true) {
            is_numeric($value) => (int) $value,
            default => null,
        };
    }
}
