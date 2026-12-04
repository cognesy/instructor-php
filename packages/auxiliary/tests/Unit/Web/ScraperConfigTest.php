<?php declare(strict_types=1);

use Cognesy\Auxiliary\Web\Config\ScraperConfig;
use Cognesy\Auxiliary\Web\Scraper;
use Cognesy\Auxiliary\Web\Scrapers\BasicReader;
use Cognesy\Auxiliary\Web\Scrapers\FallbackScraper;
use Cognesy\Auxiliary\Web\Scrapers\FirecrawlDriver;
use Cognesy\Auxiliary\Web\Webpage;

it('uses injected scraper config default without static settings', function () {
    $config = ScraperConfig::fromArray([
        'defaultScraper' => 'firecrawl',
        'scrapers' => [
            'firecrawl' => [
                'baseUri' => 'https://api.firecrawl.dev/v2/scrape',
                'apiKey' => 'test-key',
            ],
        ],
    ]);

    $driver = Scraper::fromDriver(config: $config);

    expect($driver)->toBeInstanceOf(FirecrawlDriver::class);
});

it('allows explicit scraper selection over injected default', function () {
    $config = ScraperConfig::fromArray([
        'defaultScraper' => 'firecrawl',
        'scrapers' => [
            'firecrawl' => [
                'baseUri' => 'https://api.firecrawl.dev/v2/scrape',
                'apiKey' => 'test-key',
            ],
        ],
    ]);

    $driver = Scraper::fromDriver('none', $config);

    expect($driver)->toBeInstanceOf(BasicReader::class);
});

it('throws on unknown scraper name', function () {
    expect(fn() => Scraper::fromDriver('unknown-driver', new ScraperConfig()))
        ->toThrow(Exception::class, 'Unknown scraper requested: unknown-driver');
});

it('fails fast on invalid typed scraper config data', function () {
    expect(fn() => ScraperConfig::fromArray([
        'defaultScraper' => 'firecrawl',
        'scrapers' => [
            'firecrawl' => 'invalid',
        ],
    ]))
        ->toThrow(\InvalidArgumentException::class);
});

it('composes the configured default path and keeps explicit selection single-driver', function () {
    $config = ScraperConfig::fromArray([
        'defaultScraper' => 'none',
        'fallbackScrapers' => ['browsershot', 'jinareader'],
    ]);

    $page = Webpage::fromUrl('data:text/html,%3Ctitle%3EPrimary%3C%2Ftitle%3E', config: $config);

    expect($config->fallbackScrapers)->toBe(['browsershot', 'jinareader'])
        ->and(Scraper::fromDriver(config: $config))->toBeInstanceOf(FallbackScraper::class)
        ->and(Scraper::fromDriver('none', $config))->toBeInstanceOf(BasicReader::class)
        ->and($page->title())->toBe('Primary');
});

it('rejects invalid fallback settings before any fetch', function (mixed $fallbacks) {
    expect(fn() => ScraperConfig::fromArray(['fallbackScrapers' => $fallbacks]))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'scalar' => ['jinareader'],
    'map' => [['secondary' => 'jinareader']],
    'non-string' => [[9]],
    'empty name' => [['']],
    'duplicate' => [['jinareader', 'jinareader']],
    'repeats default' => [['none']],
]);

it('rejects an unknown fallback at driver construction', function () {
    $config = new ScraperConfig(fallbackScrapers: ['unknown-driver']);

    expect(fn() => Scraper::fromDriver(config: $config))
        ->toThrow(Exception::class, 'Unknown scraper requested: unknown-driver');
});
