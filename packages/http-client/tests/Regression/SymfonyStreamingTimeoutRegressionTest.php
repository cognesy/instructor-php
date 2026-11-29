<?php declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Drivers\Symfony\SymfonyHttpResponseAdapter;
use Cognesy\Http\Events\HttpStreamCompleted;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

it('fails and releases a streamed response on idle timeout instead of reporting partial success', function () {
    $events = new EventDispatcher();
    $completed = [];
    $events->addListener(HttpStreamCompleted::class, static function (HttpStreamCompleted $event) use (&$completed): void {
        $completed[] = $event->data;
    });
    $raw = new MockResponse((static function (): Generator {
        yield 'prefix';
        yield ''; // Symfony MockResponse's documented idle-timeout chunk.
        yield 'unreachable';
    })(), ['http_code' => 200]);
    $client = new MockHttpClient($raw);
    $transportResponse = $client->request('GET', 'https://example.test/stream');
    $response = (new SymfonyHttpResponseAdapter($client, $transportResponse, $events, true, 'timeout-test'))->toHttpResponse();
    $received = '';
    expect(function () use ($response, &$received): void {
        foreach ($response->stream() as $chunk) { $received .= $chunk; }
    })->toThrow(TimeoutException::class);
    expect($received)->toBe('prefix')
        ->and($transportResponse->getInfo('canceled'))->toBeTrue()
        ->and($completed)->toHaveCount(1)
        ->and($completed[0]['outcome'])->toBe('failed');
});
