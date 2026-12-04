<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web\Scrapers;

use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Cognesy\Auxiliary\Web\Data\ScrapeUsage;
use Cognesy\Utils\Time\ClockInterface;
use Cognesy\Utils\Time\SystemClock;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;

final class CachedScraper implements CanGetUrlContent
{
    private const int MAX_ENTRIES = 128;

    /** @var array<string, array{content: string, expiresAt: DateTimeImmutable}> */
    private array $entries = [];
    private readonly DateInterval $ttl;

    public function __construct(
        private readonly CanGetUrlContent $scraper,
        int $ttlSeconds,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly ?ScrapeUsage $usage = null,
    ) {
        if ($ttlSeconds <= 0) {
            throw new InvalidArgumentException('Scrape cache TTL must be positive');
        }
        $this->ttl = new DateInterval("PT{$ttlSeconds}S");
    }

    #[\Override]
    public function getContent(string $url, array $options = []): string {
        $key = $this->cacheKey($url, $options);
        if ($key === null) {
            return $this->scraper->getContent($url, $options);
        }

        $entry = $this->entries[$key] ?? null;
        if ($entry !== null && $entry['expiresAt'] > $this->clock->now()) {
            $this->usage?->recordCacheHit();
            return $entry['content'];
        }
        unset($this->entries[$key]);

        $content = $this->scraper->getContent($url, $options);
        if (trim($content) === '') {
            return $content;
        }

        if (count($this->entries) >= self::MAX_ENTRIES) {
            array_shift($this->entries);
        }
        $this->entries[$key] = [
            'content' => $content,
            'expiresAt' => $this->clock->now()->add($this->ttl),
        ];
        return $content;
    }

    private function cacheKey(string $url, array $options): ?string {
        foreach ($options as $value) {
            if ($value !== null && !is_scalar($value)) {
                return null;
            }
        }
        return hash('sha256', serialize([$url, $options]));
    }
}
