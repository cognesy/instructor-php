<?php declare(strict_types=1);

use Cognesy\Auxiliary\Web\Contracts\CanGetUrlContent;
use Cognesy\Auxiliary\Web\Scrapers\FallbackScraper;

it('tries scrapers in order and returns the first nonblank content', function () {
    $url = 'https://example.test/article?a=1';
    $options = ['render_js' => true];
    $attempts = [];
    $primary = $this->createMock(CanGetUrlContent::class);
    $primary->expects($this->once())->method('getContent')->with($url, $options)->willReturnCallback(
        function () use (&$attempts): string {
            $attempts[] = 'primary';
            return " \n";
        },
    );
    $unavailable = $this->createMock(CanGetUrlContent::class);
    $unavailable->expects($this->once())->method('getContent')->with($url, $options)->willReturnCallback(
        function () use (&$attempts): never {
            $attempts[] = 'unavailable';
            throw new RuntimeException('provider unavailable');
        },
    );
    $html = " <p>Page</p>\n";
    $available = $this->createMock(CanGetUrlContent::class);
    $available->expects($this->once())->method('getContent')->with($url, $options)->willReturnCallback(
        function () use (&$attempts, $html): string {
            $attempts[] = 'available';
            return $html;
        },
    );
    $unused = $this->createMock(CanGetUrlContent::class);
    $unused->expects($this->never())->method('getContent');

    $scraper = new FallbackScraper($primary, $unavailable, $available, $unused);

    expect($scraper->getContent($url, $options))->toBe($html)
        ->and($attempts)->toBe(['primary', 'unavailable', 'available']);
});

it('returns empty content when all scrapers are blank', function () {
    $blank = $this->createStub(CanGetUrlContent::class);
    $blank->method('getContent')->willReturn(" \n");

    expect((new FallbackScraper($blank, $blank))->getContent('https://example.test'))->toBe('');
});

it('rethrows the last provider exception when no scraper returns content', function () {
    $primary = $this->createStub(CanGetUrlContent::class);
    $primary->method('getContent')->willThrowException(new RuntimeException('primary failed'));
    $fallback = $this->createStub(CanGetUrlContent::class);
    $fallback->method('getContent')->willThrowException(new RuntimeException('fallback failed'));
    $blank = $this->createStub(CanGetUrlContent::class);
    $blank->method('getContent')->willReturn('');

    expect(fn() => (new FallbackScraper($primary, $fallback, $blank))->getContent('https://example.test'))
        ->toThrow(RuntimeException::class, 'fallback failed');
});

it('propagates programming errors without trying another provider', function (Throwable $failure) {
    $primary = $this->createStub(CanGetUrlContent::class);
    $primary->method('getContent')->willThrowException($failure);
    $unused = $this->createMock(CanGetUrlContent::class);
    $unused->expects($this->never())->method('getContent');

    expect(fn() => (new FallbackScraper($primary, $unused))->getContent('https://example.test'))
        ->toThrow($failure::class, $failure->getMessage());
})->with([
    'invalid argument' => [new InvalidArgumentException('invalid URL')],
    'type error' => [new TypeError('bad value')],
]);
