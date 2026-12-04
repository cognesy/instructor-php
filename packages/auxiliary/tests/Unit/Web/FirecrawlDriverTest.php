<?php declare(strict_types=1);

use Cognesy\Auxiliary\Web\Scrapers\FirecrawlDriver;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

it('posts a scrape request and returns v2 HTML', function (string $baseUri, string $expectedEndpoint) {
    $html = '<html><body><p>Example</p></body></html>';
    $handler = new MockHandler([
        new Response(200, [], json_encode(['success' => true, 'data' => ['html' => $html]], JSON_THROW_ON_ERROR)),
    ]);
    $previousEndpoint = getenv('FIRECRAWL_BASE_URI');
    putenv('FIRECRAWL_BASE_URI=');
    try {
        $driver = new FirecrawlDriver($baseUri, 'test-key', new Client(['handler' => $handler]));
        $content = $driver->getContent('https://example.test/article?a=1', ['render_js' => true]);
    } finally {
        putenv($previousEndpoint === false ? 'FIRECRAWL_BASE_URI' : 'FIRECRAWL_BASE_URI=' . $previousEndpoint);
    }

    $request = $handler->getLastRequest();
    assert($request !== null);
    expect($content)->toBe($html)
        ->and($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe($expectedEndpoint)
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-key')
        ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'url' => 'https://example.test/article?a=1',
            'formats' => ['html', 'markdown'],
            'onlyMainContent' => true,
            'timeout' => 30000,
            'waitFor' => 1000,
        ]);
})->with([
    'cloud default' => ['', 'https://api.firecrawl.dev/v2/scrape'],
    'custom endpoint' => ['https://firecrawl.example.test/scrape', 'https://firecrawl.example.test/scrape'],
]);
