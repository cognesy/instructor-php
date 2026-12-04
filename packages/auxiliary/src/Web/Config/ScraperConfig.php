<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web\Config;

use Cognesy\Auxiliary\Web\Data\ScrapeUsage;
use InvalidArgumentException;

final readonly class ScraperConfig
{
    /** @var list<string> */
    public array $fallbackScrapers;

    /**
     * @param array<string, array{baseUri?: string, apiKey?: string}> $scrapers
     * @param array<array-key, mixed> $fallbackScrapers
     */
    public function __construct(
        public string $defaultScraper = 'none',
        public array $scrapers = [],
        array $fallbackScrapers = [],
        public int $cacheTtlSeconds = 0,
        public ?ScrapeUsage $usage = null,
    ) {
        if ($cacheTtlSeconds < 0) {
            throw new InvalidArgumentException('cacheTtlSeconds cannot be negative');
        }
        if (!array_is_list($fallbackScrapers)) {
            throw new InvalidArgumentException('fallbackScrapers must be an ordered list');
        }
        $validated = [];
        foreach ($fallbackScrapers as $fallback) {
            if (!is_string($fallback) || trim($fallback) === '' || $fallback === $defaultScraper || in_array($fallback, $validated, true)) {
                throw new InvalidArgumentException('fallbackScrapers must contain unique scraper names distinct from the default');
            }
            $validated[] = $fallback;
        }
        $this->fallbackScrapers = $validated;
    }

    public static function fromArray(array $data, ?ScrapeUsage $usage = null): self {
        $defaultScraper = $data['defaultScraper'] ?? 'none';
        if (!is_string($defaultScraper) || $defaultScraper === '') {
            throw new InvalidArgumentException('Invalid defaultScraper value in ScraperConfig');
        }

        $scrapers = $data['scrapers'] ?? [];
        if (!is_array($scrapers)) {
            throw new InvalidArgumentException('Invalid scrapers value in ScraperConfig');
        }

        $fallbackScrapers = $data['fallbackScrapers'] ?? [];
        if (!is_array($fallbackScrapers)) {
            throw new InvalidArgumentException('Invalid fallbackScrapers value in ScraperConfig');
        }

        $cacheTtlSeconds = $data['cacheTtlSeconds'] ?? 0;
        if (!is_int($cacheTtlSeconds)) {
            throw new InvalidArgumentException('cacheTtlSeconds must be an integer');
        }

        $normalized = [];
        foreach ($scrapers as $name => $node) {
            if (!is_string($name) || $name === '' || !is_array($node)) {
                throw new InvalidArgumentException('Invalid scraper node in ScraperConfig');
            }
            $baseUri = $node['baseUri'] ?? '';
            $apiKey = $node['apiKey'] ?? '';
            if (!is_string($baseUri) || !is_string($apiKey)) {
                throw new InvalidArgumentException("Invalid scraper credentials for '{$name}' in ScraperConfig");
            }
            $normalized[$name] = [
                'baseUri' => $baseUri,
                'apiKey' => $apiKey,
            ];
        }

        return new self(
            defaultScraper: $defaultScraper,
            scrapers: $normalized,
            fallbackScrapers: $fallbackScrapers,
            cacheTtlSeconds: $cacheTtlSeconds,
            usage: $usage,
        );
    }

    public function selectedScraper(string $requested = ''): string {
        return $requested !== '' ? $requested : $this->defaultScraper;
    }

    public function baseUriFor(string $scraper): string {
        return $this->scrapers[$scraper]['baseUri'] ?? '';
    }

    public function apiKeyFor(string $scraper): string {
        return $this->scrapers[$scraper]['apiKey'] ?? '';
    }
}

