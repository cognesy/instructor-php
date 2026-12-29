<?php declare(strict_types=1);

namespace Cognesy\Auxiliary\Web;

use Cognesy\Auxiliary\Web\Config\ScraperConfig;
use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Cognesy\Auxiliary\Web\Scrapers\BasicReader;
use Cognesy\Auxiliary\Web\Scrapers\BrowsershotDriver;
use Cognesy\Auxiliary\Web\Scrapers\CachedScraper;
use Cognesy\Auxiliary\Web\Scrapers\ContextDevDriver;
use Cognesy\Auxiliary\Web\Scrapers\FallbackScraper;
use Cognesy\Auxiliary\Web\Scrapers\FirecrawlDriver;
use Cognesy\Auxiliary\Web\Scrapers\JinaReaderDriver;
use Cognesy\Auxiliary\Web\Scrapers\ScrapFlyDriver;
use Cognesy\Auxiliary\Web\Scrapers\ScrapingBeeDriver;
use Cognesy\Auxiliary\Web\Scrapers\UnmeteredScraper;
use Exception;

class Scraper
{
    public static function fromDriver(string $scraper = '', ?ScraperConfig $config = null) : CanGetUrlContent {
        $config ??= new ScraperConfig();
        $driver = self::makeDriver($config->selectedScraper($scraper), $config);
        if ($scraper === '' && $config->fallbackScrapers !== []) {
            $fallbacks = array_map(fn(string $name): CanGetUrlContent => self::makeDriver($name, $config), $config->fallbackScrapers);
            $driver = new FallbackScraper($driver, ...$fallbacks);
        }

        if ($config->cacheTtlSeconds === 0) {
            return $driver;
        }
        return new CachedScraper($driver, $config->cacheTtlSeconds, usage: $config->usage);
    }

    private static function makeDriver(string $scraper, ScraperConfig $config): CanGetUrlContent {
        $baseUrl = $config->baseUriFor($scraper);
        $apiKey = $config->apiKeyFor($scraper);

        $driver = match($scraper) {
            'none' => new BasicReader(),
            'browsershot' => new BrowsershotDriver(),
            'context' => new ContextDevDriver($baseUrl, $apiKey, usage: $config->usage),
            'firecrawl' => new FirecrawlDriver($baseUrl, $apiKey, usage: $config->usage),
            'jinareader' => new JinaReaderDriver($baseUrl, $apiKey, usage: $config->usage),
            'scrapfly' => new ScrapFlyDriver($baseUrl, $apiKey, usage: $config->usage),
            'scrapingbee' => new ScrapingBeeDriver($baseUrl, $apiKey, usage: $config->usage),
            default => throw new Exception("Unknown scraper requested: $scraper"),
        };
        if ($config->usage !== null && ($driver instanceof BasicReader || $driver instanceof BrowsershotDriver)) {
            return new UnmeteredScraper($driver, $scraper, $config->usage);
        }
        return $driver;
    }
}
