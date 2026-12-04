<?php declare(strict_types=1);

use Cognesy\Auxiliary\Web\Scrapers\JinaReaderDriver;
use Cognesy\Auxiliary\Web\Webpage;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

it('sends the target unchanged with HTML output and the expected credentials', function (
    string $target,
    string $apiKey,
    string $configuredKey,
    string $legacyKey,
    string $authorization,
) {
    $html = '<html><head><title>Example</title></head><body><a href="https://example.test/next">Next</a></body></html>';
    $handler = new MockHandler([new Response(200, ['Content-Type' => 'text/plain'], $html)]);
    $environment = [
        'JINA_READER_BASE_URI' => '',
        'JINAREADER_API_KEY' => $configuredKey,
        'JINA_READER_API_KEY' => $legacyKey,
    ];
    $previous = [];
    foreach ($environment as $key => $value) {
        $previous[$key] = getenv($key);
        putenv($key . '=' . $value);
    }

    try {
        $driver = new JinaReaderDriver(apiKey: $apiKey, client: new Client(['handler' => $handler]));
        $page = (new Webpage($driver))->get($target);
    } finally {
        foreach ($previous as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }

    $request = $handler->getLastRequest();
    assert($request !== null);
    expect($request->getMethod())->toBe('POST')
        ->and((string) $request->getUri())->toBe('https://r.jina.ai/')
        ->and($request->getHeaderLine('Authorization'))->toBe($authorization)
        ->and($request->getHeaderLine('X-Respond-With'))->toBe('html')
        ->and($request->getHeaderLine('Accept'))->toBe('text/plain')
        ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe(['url' => $target])
        ->and($page->content())->toBe($html)
        ->and($page->title())->toBe('Example')
        ->and($page->links()[0]->url)->toBe('https://example.test/next');
})->with([
    'explicit credentials' => ['https://example.test/article', 'explicit', 'configured', 'legacy', 'Bearer explicit'],
    'configured credentials' => ['https://example.test/article?a=1#heading', '', 'configured', 'legacy', 'Bearer configured'],
    'legacy credentials' => ['https://example.test/article', '', '', 'legacy', 'Bearer legacy'],
    'anonymous' => ['https://example.test/article', '', '', '', ''],
]);

it('returns empty content for an HTTP error', function () {
    $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(429)]))]);
    $driver = new JinaReaderDriver('https://reader.example.test/', 'test-key', $client);

    expect($driver->getContent('https://example.test/article'))->toBe('');
});
