<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Data;

use Cognesy\Utils\Profiler\TracksObjectCreation;

/**
 * Token counts by category. Categories do not overlap: a token is counted in exactly one,
 * so their sum is the total. Usage formats take cached and reasoning tokens out of provider
 * totals that include them.
 */
class InferenceUsage
{
    use TracksObjectCreation;

    public function __construct(
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheWriteTokens = 0,
        public int $cacheReadTokens = 0,
        public int $reasoningTokens = 0,
        private readonly ?UsageObservation $observation = null,
    ) {
        $this->trackObjectCreation();
    }

    // CONSTRUCTORS ///////////////////////////////////////////////////////

    public static function none() : InferenceUsage {
        return new self();
    }

    public static function fromArray(array $value) : self {
        return new self(
            inputTokens: (int) ($value['input'] ?? 0),
            outputTokens: (int) ($value['output'] ?? 0),
            cacheWriteTokens: (int) ($value['cacheWrite'] ?? 0),
            cacheReadTokens: (int) ($value['cacheRead'] ?? 0),
            reasoningTokens: (int) ($value['reasoning'] ?? 0),
            observation: isset($value['reported']) ? new UsageObservation($value['reported']) : null,
        );
    }

    // ACCESSORS /////////////////////////////////////////////////////////

    public function observation(): UsageObservation {
        return $this->observation?->matching($this) ?? new UsageObservation([]);
    }

    /**
     * Token counts keyed for lifecycle event payloads (inputTokens, outputTokens,
     * cacheWriteTokens, cacheReadTokens, reasoningTokens, totalTokens). Shared by
     * the success/usage/completed events so the schema has one owner.
     *
     * @return array<string,int>
     */
    public function toTokenCounts() : array {
        return [
            'inputTokens' => $this->inputTokens,
            'outputTokens' => $this->outputTokens,
            'cacheWriteTokens' => $this->cacheWriteTokens,
            'cacheReadTokens' => $this->cacheReadTokens,
            'reasoningTokens' => $this->reasoningTokens,
            'totalTokens' => $this->total(),
        ];
    }

    public function total() : int {
        return $this->inputTokens
            + $this->outputTokens
            + $this->cacheWriteTokens
            + $this->cacheReadTokens
            + $this->reasoningTokens;
    }

    public function input() : int {
        return $this->inputTokens;
    }

    public function output() : int {
        return $this->outputTokens
            + $this->reasoningTokens;
    }

    public function cache() : int {
        return $this->cacheWriteTokens
            + $this->cacheReadTokens;
    }

    // MUTATORS ///////////////////////////////////////////////////////////

    public function withAccumulated(InferenceUsage $usage) : self {
        return new self(
            inputTokens: $this->inputTokens + $usage->inputTokens,
            outputTokens: $this->outputTokens + $usage->outputTokens,
            cacheWriteTokens: $this->cacheWriteTokens + $usage->cacheWriteTokens,
            cacheReadTokens: $this->cacheReadTokens + $usage->cacheReadTokens,
            reasoningTokens: $this->reasoningTokens + $usage->reasoningTokens,
            observation: $this->observation()->plus($usage->observation()),
        );
    }

    public function with(
        ?int $inputTokens = null,
        ?int $outputTokens = null,
        ?int $cacheWriteTokens = null,
        ?int $cacheReadTokens = null,
        ?int $reasoningTokens = null,
    ) : self {
        return new self(
            inputTokens: $inputTokens ?? $this->inputTokens,
            outputTokens: $outputTokens ?? $this->outputTokens,
            cacheWriteTokens: $cacheWriteTokens ?? $this->cacheWriteTokens,
            cacheReadTokens: $cacheReadTokens ?? $this->cacheReadTokens,
            reasoningTokens: $reasoningTokens ?? $this->reasoningTokens,
            observation: $this->observation(),
        );
    }

    // SERIALIZATION ///////////////////////////////////////////////////////

    public function toString() : string {
        return "Tokens: {$this->total()} (i:{$this->inputTokens} o:{$this->outputTokens} c:{$this->cache()} r:{$this->reasoningTokens})";
    }

    public function toArray() : array {
        $data = [
            'input' => $this->inputTokens,
            'output' => $this->outputTokens,
            'cacheWrite' => $this->cacheWriteTokens,
            'cacheRead' => $this->cacheReadTokens,
            'reasoning' => $this->reasoningTokens,
        ];
        if ($this->observation !== null) {
            $data['reported'] = $this->observation()->toArray();
        }
        return $data;
    }
}
