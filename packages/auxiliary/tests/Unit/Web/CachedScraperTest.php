<?php declare(strict_types=1);

use Cognesy\Auxiliary\Web\Config\ScraperConfig;
use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Cognesy\Auxiliary\Web\Scrapers\CachedScraper;
use Cognesy\Auxiliary\Web\Scrapers\FallbackScraper;
use Cognesy\Auxiliary\Web\Webpage;
use Cognesy\Utils\Time\VirtualClock;

it('skips every provider on a hit and retries the chain at expiry', function () {
    $clock = VirtualClock::at('2026-01-01T00:00:00Z');
    $url = 'https://example.test/article';
    $options = ['render_js' => true];
    $primary = $this->createMock(CanGetUrlContent::class);
    $primary->expects($this->exactly(2))->method('getContent')->with($url, $options)->willReturn('');
    $fallback = $this->createMock(CanGetUrlContent::class);
    $fallback->expects($this->exactly(2))->method('getContent')->with($url, $options)->willReturnCallback(
        function () use ($clock): string {
            $clock->advance(5);
            return $clock->now()->format('H:i:s');
        },
    );
    $scraper = new CachedScraper(new FallbackScraper($primary, $fallback), 10, $clock);

    expect($scraper->getContent($url, $options))->toBe('00:00:05');
    $clock->advance(9);
    expect($scraper->getContent($url, $options))->toBe('00:00:05');
    $clock->advance(1);
    expect($scraper->getContent($url, $options))->toBe('00:00:20');
});

it('keeps distinct URLs and provider options in separate entries', function () {
    $provider = $this->createMock(CanGetUrlContent::class);
    $provider->expects($this->exactly(3))->method('getContent')->willReturn('first', 'second', 'third');
    $scraper = new CachedScraper($provider, 60);
    $url = 'https://example.test/article';

    expect($scraper->getContent($url, ['render_js' => false]))->toBe('first')
        ->and($scraper->getContent($url, ['render_js' => true]))->toBe('second')
        ->and($scraper->getContent($url . '?a=1', ['render_js' => false]))->toBe('third')
        ->and($scraper->getContent($url, ['render_js' => false]))->toBe('first');
});

it('retries blank responses and exceptions and bypasses complex options', function () {
    $responses = new ArrayIterator([' ', new RuntimeException('provider unavailable'), '3', '4', '5']);
    $provider = $this->createMock(CanGetUrlContent::class);
    $provider->expects($this->exactly(5))->method('getContent')->willReturnCallback(
        function () use ($responses): string {
            $response = $responses->current();
            $responses->next();
            if ($response instanceof RuntimeException) {
                throw $response;
            }
            return $response;
        },
    );
    $scraper = new CachedScraper($provider, 60);
    $url = 'https://example.test/article';
    $complex = ['callback' => static fn() => null];

    expect($scraper->getContent($url))->toBe(' ');
    expect(fn() => $scraper->getContent($url))->toThrow(RuntimeException::class, 'provider unavailable');
    expect($scraper->getContent($url))->toBe('3')
        ->and($scraper->getContent($url, $complex))->toBe('4')
        ->and($scraper->getContent($url, $complex))->toBe('5');
});

it('opts in through Webpage config and scopes cached responses to the scraper', function () {
    $file = tempnam(sys_get_temp_dir(), 'cached-scraper-');
    assert($file !== false);
    try {
        file_put_contents($file, '<title>Original</title>');
        $config = ScraperConfig::fromArray(['cacheTtlSeconds' => 60]);
        $cached = Webpage::withScraper(config: $config);
        $uncached = Webpage::withScraper();
        $cached->get($file);
        $uncached->get($file);
        file_put_contents($file, '<title>Updated</title>');

        expect($cached->get($file)->title())->toBe('Original')
            ->and($uncached->get($file)->title())->toBe('Updated')
            ->and(Webpage::fromUrl($file, config: $config)->title())->toBe('Updated');
    } finally {
        unlink($file);
    }
});

it('rejects invalid configured cache TTLs', function (mixed $ttl) {
    expect(fn() => ScraperConfig::fromArray(['cacheTtlSeconds' => $ttl]))
        ->toThrow(InvalidArgumentException::class);
})->with([-1, '10', 1.5]);
