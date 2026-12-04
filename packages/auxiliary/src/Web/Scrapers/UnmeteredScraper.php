<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web\Scrapers;

use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Cognesy\Auxiliary\Web\Data\ScrapeUsage;

/** Counts attempts from drivers that do not report billing units. */
final readonly class UnmeteredScraper implements CanGetUrlContent
{
    public function __construct(
        private CanGetUrlContent $scraper,
        private string $name,
        private ScrapeUsage $usage,
    ) {}

    #[\Override]
    public function getContent(string $url, array $options = []): string {
        $this->usage->recordAttempt($this->name);
        return $this->scraper->getContent($url, $options);
    }
}
