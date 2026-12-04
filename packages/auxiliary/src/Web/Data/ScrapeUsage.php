<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web\Data;

/** Caller-owned totals for scrape attempts and cache hits. */
final class ScrapeUsage
{
    /** @var array<string, array{attempts: int, unknownCostAttempts: int, units: array<string, int>}> */
    private array $providers = [];
    private int $cacheHits = 0;

    /** @internal Recorded at the provider boundary. */
    public function recordAttempt(string $provider, ?string $unit = null, mixed $reportedQuantity = null): void {
        $totals = $this->providers[$provider] ?? ['attempts' => 0, 'unknownCostAttempts' => 0, 'units' => []];
        $totals['attempts']++;

        $quantity = self::parseQuantity($reportedQuantity);
        $previous = $unit === null ? 0 : ($totals['units'][$unit] ?? 0);
        if ($unit === null || $quantity === null || $quantity > PHP_INT_MAX - $previous) {
            $totals['unknownCostAttempts']++;
        } else {
            $totals['units'][$unit] = $previous + $quantity;
        }
        $this->providers[$provider] = $totals;
    }

    /** @internal Recorded when a response is served locally. */
    public function recordCacheHit(): void {
        $this->cacheHits++;
    }

    /** @return array<string, array{attempts: int, unknownCostAttempts: int, units: array<string, int>}> */
    public function providers(): array {
        return $this->providers;
    }

    public function cacheHits(): int {
        return $this->cacheHits;
    }

    private static function parseQuantity(mixed $value): ?int {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $quantity = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $quantity === false ? null : $quantity;
    }
}
