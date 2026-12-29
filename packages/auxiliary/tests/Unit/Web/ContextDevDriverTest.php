<?php declare(strict_types=1);

use Cognesy\Auxiliary\Web\Config\ScraperConfig;
use Cognesy\Auxiliary\Web\Data\ScrapeUsage;
use Cognesy\Auxiliary\Web\Scraper;
use Cognesy\Auxiliary\Web\Scrapers\ContextDevDriver;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

it('requests Context HTML and records reported credits', function (string $endpoint, string $expected) {
    $history = [];
    $handler = HandlerStack::create(new MockHandler([new Response(200, [], json_encode([
        'html' => ['requested' => true, 'success' => true, 'data' => '<p>Example</p>'],
        'key_metadata' => ['credits_consumed' => 2],
    ], JSON_THROW_ON_ERROR))]));
    $handler->push(Middleware::history($history));
    $usage = new ScrapeUsage();
    $previousEndpoint = getenv('CONTEXT_DEV_BASE_URI');
    putenv('CONTEXT_DEV_BASE_URI=');
    try {
        $driver = new ContextDevDriver($endpoint, 'test-key', new Client(['handler' => $handler]), $usage);
        $content = $driver->getContent('https://example.test/article');
    } finally {
        putenv($previousEndpoint === false ? 'CONTEXT_DEV_BASE_URI' : 'CONTEXT_DEV_BASE_URI=' . $previousEndpoint);
    }

    expect($content)->toBe('<p>Example</p>');
    $request = $history[0]['request'];
    expect((string) $request->getUri())->toBe($expected)
        ->and($request->getMethod())->toBe('POST')
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer test-key')
        ->and(json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'url' => 'https://example.test/article', 'formats' => ['html' => true], 'timeoutOpts' => ['milliseconds' => 30_000],
        ])
        ->and($history[0]['options']['allow_redirects'])->toBeFalse()
        ->and($history[0]['options']['timeout'])->toBe(35)
        ->and($usage->providers()['context'])->toBe(['attempts' => 1, 'unknownCostAttempts' => 0, 'units' => ['credits' => 2]]);
})->with([
    'default' => ['', 'https://api.context.dev/v1/web/scrape'],
    'custom' => ['https://context.example.test/scrape', 'https://context.example.test/scrape'],
]);

it('rejects non-success HTTP responses without disclosing provider text', function (int $status) {
    $driver = new ContextDevDriver('', 'test-key', new Client(['handler' => new MockHandler([
        new Response($status, [], 'test-key provider diagnostic'),
    ])]));
    try {
        $driver->getContent('https://example.test');
        test()->fail('Expected a safe failure');
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toBe('Context scrape request failed.')
            ->and($error->getPrevious())->toBeNull()
            ->and((string) $error)->not->toContain('test-key');
    }
})->with([301, 401, 402, 429, 500]);

it('rejects malformed or unsuccessful HTML envelopes', function (string $body) {
    $driver = new ContextDevDriver('', 'test-key', new Client(['handler' => new MockHandler([new Response(200, [], $body)])]));
    expect(fn() => $driver->getContent('https://example.test'))->toThrow(RuntimeException::class, 'Context scrape request failed.');
})->with([
    '{invalid', '{}', '{"html":null}', '{"html":{"requested":false,"success":true,"data":"x"}}',
    '{"html":{"requested":true,"success":false,"data":"test-key"}}',
    '{"html":{"requested":true,"success":true,"data":null}}',
    '{"html":{"requested":true,"success":true,"data":7}}',
]);

it('retains valid empty HTML and counts missing cost as unknown', function () {
    $usage = new ScrapeUsage();
    $driver = new ContextDevDriver('', 'test-key', new Client(['handler' => new MockHandler([
        new Response(200, [], '{"html":{"requested":true,"success":true,"data":""}}'),
    ])]), $usage);
    expect($driver->getContent('https://example.test'))->toBe('')
        ->and($usage->providers()['context'])->toBe(['attempts' => 1, 'unknownCostAttempts' => 1, 'units' => []]);
});

it('does not chain transport exceptions carrying credentials', function () {
    $key = "key'\\secret";
    $usage = new ScrapeUsage();
    $handler = new MockHandler([new ConnectException('credential ' . $key . ' ' . var_export($key, true), new Request('POST', 'https://api.context.dev'))]);
    $driver = new ContextDevDriver('', $key, new Client(['handler' => $handler]), $usage);
    try {
        $driver->getContent('https://example.test');
        test()->fail('Expected a safe failure');
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toBe('Context scrape request failed.')
            ->and($error->getPrevious())->toBeNull()
            ->and((string) $error)->not->toContain($key, var_export($key, true))
            ->and($usage->providers()['context']['attempts'])->toBe(1);
    }
});

it('rejects a blank key before any HTTP request', function () {
    $driver = new ContextDevDriver('', '   ', new Client(['handler' => new MockHandler([])]));
    expect(fn() => $driver->getContent('https://example.test'))->toThrow(InvalidArgumentException::class, 'Context API key is required.');
});

it('uses the existing factory and preserves its unconfigured default', function () {
    $config = new ScraperConfig(scrapers: ['context' => ['apiKey' => 'test-key']]);
    expect(Scraper::fromDriver('context', $config))->toBeInstanceOf(ContextDevDriver::class)
        ->and(Scraper::fromDriver())->toBeInstanceOf(Cognesy\Auxiliary\Web\Scrapers\BasicReader::class);
});
