<?php declare(strict_types=1);

use Cognesy\Auxiliary\Web\Config\ScraperConfig;
use Cognesy\Auxiliary\Web\Data\ScrapeUsage;
use Cognesy\Auxiliary\Web\Scrapers\CachedScraper;
use Cognesy\Auxiliary\Web\Scrapers\FallbackScraper;
use Cognesy\Auxiliary\Web\Scrapers\FirecrawlDriver;
use Cognesy\Auxiliary\Web\Scrapers\JinaReaderDriver;
use Cognesy\Auxiliary\Web\Scrapers\ScrapFlyDriver;
use Cognesy\Auxiliary\Web\Scrapers\ScrapingBeeDriver;
use Cognesy\Auxiliary\Web\Webpage;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

it('records provider-reported units without changing the content', function (
    string $driverClass,
    string $provider,
    string $unit,
    array $headers,
    string $body,
) {
    $usage = new ScrapeUsage();
    $handler = new MockHandler([new Response(200, $headers, $body)]);
    $driver = new $driverClass('https://provider.test/', 'dummy', new Client(['handler' => $handler]), $usage);

    expect($driver->getContent('https://example.test/'))->toBe('<p>Example</p>')
        ->and($usage->providers())->toBe([
            $provider => ['attempts' => 1, 'unknownCostAttempts' => 0, 'units' => [$unit => 7]],
        ])
        ->and($usage->cacheHits())->toBe(0);
})->with([
    'Firecrawl credits' => [FirecrawlDriver::class, 'firecrawl', 'credits', [], '{"data":{"html":"<p>Example</p>","metadata":{"creditsUsed":7}}}'],
    'Jina tokens' => [JinaReaderDriver::class, 'jinareader', 'tokens', ['X-Usage-Tokens' => '7'], '<p>Example</p>'],
    'Scrapfly credits' => [ScrapFlyDriver::class, 'scrapfly', 'credits', ['X-Scrapfly-Api-Cost' => '7'], '{"result":{"content":"<p>Example</p>"}}'],
    'ScrapingBee credits' => [ScrapingBeeDriver::class, 'scrapingbee', 'credits', ['Spb-cost' => '7'], '<p>Example</p>'],
]);

it('meters each fallback attempt and counts a cache hit separately', function () {
    $usage = new ScrapeUsage();
    $jinaHandler = new MockHandler([new Response(429, ['X-Usage-Tokens' => '0'])]);
    $beeHandler = new MockHandler([new Response(200, ['Spb-cost' => '5'], '<p>Example</p>')]);
    $jina = new JinaReaderDriver('https://jina.test/', 'dummy', new Client(['handler' => HandlerStack::create($jinaHandler)]), $usage);
    $bee = new ScrapingBeeDriver('https://bee.test/', 'dummy', new Client(['handler' => $beeHandler]), $usage);
    $scraper = new CachedScraper(new FallbackScraper($jina, $bee), 60, usage: $usage);

    expect($scraper->getContent('https://example.test/'))->toBe('<p>Example</p>')
        ->and($scraper->getContent('https://example.test/'))->toBe('<p>Example</p>')
        ->and($usage->providers())->toBe([
            'jinareader' => ['attempts' => 1, 'unknownCostAttempts' => 0, 'units' => ['tokens' => 0]],
            'scrapingbee' => ['attempts' => 1, 'unknownCostAttempts' => 0, 'units' => ['credits' => 5]],
        ])
        ->and($usage->cacheHits())->toBe(1);
});

it('connects the collector to the configured Webpage and keeps unknown cost explicit', function () {
    $usage = new ScrapeUsage();
    $config = ScraperConfig::fromArray(['cacheTtlSeconds' => 60], usage: $usage);
    $page = Webpage::withScraper(config: $config);
    $url = 'data:text/html,%3Ctitle%3EExample%3C%2Ftitle%3E';

    expect($page->get($url)->title())->toBe('Example')
        ->and($page->get($url)->title())->toBe('Example')
        ->and($usage->providers())->toBe([
            'none' => ['attempts' => 1, 'unknownCostAttempts' => 1, 'units' => []],
        ])
        ->and($usage->cacheHits())->toBe(1);
});

it('totals usable measurements and counts malformed and missing measurements separately', function () {
    $usage = new ScrapeUsage();
    $handler = new MockHandler([
        new Response(200, ['Spb-cost' => '2'], 'example'),
        new Response(200, ['Spb-cost' => '3'], 'example'),
        new Response(200, ['Spb-cost' => '-1'], 'example'),
        new Response(200, [], 'example'),
    ]);
    $driver = new ScrapingBeeDriver('https://bee.test/', 'dummy', new Client(['handler' => $handler]), $usage);

    for ($i = 0; $i < 4; $i++) {
        $driver->getContent('https://example.test/');
    }

    expect($usage->providers()['scrapingbee'])->toBe([
        'attempts' => 4, 'unknownCostAttempts' => 2, 'units' => ['credits' => 5],
    ]);
});

it('counts a connection failure without inventing billed units', function () {
    $usage = new ScrapeUsage();
    $handler = new MockHandler([new ConnectException('offline', new Request('POST', 'https://jina.test/'))]);
    $driver = new JinaReaderDriver('https://jina.test/', 'dummy', new Client(['handler' => $handler]), $usage);

    expect($driver->getContent('https://example.test/'))->toBe('')
        ->and($usage->providers()['jinareader'])->toBe([
            'attempts' => 1, 'unknownCostAttempts' => 1, 'units' => [],
        ]);
});
