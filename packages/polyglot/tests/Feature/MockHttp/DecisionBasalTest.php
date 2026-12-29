<?php

declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Contracts\CanSendHttpRequests;
use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Data\HttpRequest;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Http\Exceptions\HttpRequestException;
use Cognesy\Http\PendingHttpResponse;
use Cognesy\Polyglot\Decision\Collections\Questions;
use Cognesy\Polyglot\Decision\Config\DecisionConfig;
use Cognesy\Polyglot\Decision\Creation\DecisionDriverRegistry;
use Cognesy\Polyglot\Decision\Data\DecisionRequest;
use Cognesy\Polyglot\Decision\Exceptions\DecisionAuthenticationException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionInvalidRequestException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionProviderException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionRateLimitException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionTransientException;
use Cognesy\Polyglot\Decision\Questions\Noul;

it('executes a keyless Basal decision through its registered driver', function (): void {
    $mock = new MockHttpDriver;
    $mock->on()
        ->post('http://127.0.0.1:8000/v1/systemone')
        ->withJsonSubset(['model' => 'basal-3.0-mini'])
        ->replyJson([
            'model' => 'basal-3.0-mini',
            'answers' => ['safe' => [
                'type' => 'noul',
                'noul' => 0.8,
                'probabilities' => ['true' => 0.8, 'false' => 0.2],
                'confidence' => 0.8,
            ]],
            'usage' => ['input_tokens' => 12, 'output_tokens' => 3],
        ], headers: [
            'x-request-id' => 'request-1',
        ]);
    $http = (new HttpClientBuilder)->withDriver($mock)->create();
    $driver = DecisionDriverRegistry::default()->makeDriver(
        'basal',
        decisionBasalFeatureConfig(),
        $http,
        new EventDispatcher,
    );

    $response = $driver->handle(decisionBasalFeatureRequest());

    expect($response->answers()->noul('safe')->probability())->toBe(0.8)
        ->and($response->providerRequestId()->toString())->toBe('request-1')
        ->and($mock->getLastRequest()?->headers())->not->toHaveKey('Authorization');
});

it('classifies Basal HTTP failures safely', function (
    int $status,
    string $exceptionClass,
    bool $retriable,
): void {
    $mock = new MockHttpDriver;
    $mock->on()
        ->post('http://127.0.0.1:8000/v1/systemone')
        ->replyJson(
            ['error' => 'provider-body-sentinel'],
            status: $status,
            headers: ['Retry-After' => '2'],
        );
    $http = (new HttpClientBuilder)->withDriver($mock)->create();
    $driver = DecisionDriverRegistry::default()->makeDriver(
        'basal',
        decisionBasalFeatureConfig(),
        $http,
        new EventDispatcher,
    );

    try {
        $driver->handle(decisionBasalFeatureRequest());
        test()->fail('Expected the Basal driver to reject the HTTP failure.');
    } catch (DecisionProviderException $exception) {
        expect($exception)->toBeInstanceOf($exceptionClass)
            ->and($exception->statusCode)->toBe($status)
            ->and($exception->retryAfter)->toBe('2')
            ->and($exception->isRetriable())->toBe($retriable)
            ->and($exception->getMessage())->not->toContain('provider-body-sentinel');
    }
})->with([
    'authentication' => [401, DecisionAuthenticationException::class, false],
    'forbidden' => [403, DecisionAuthenticationException::class, false],
    'invalid request' => [422, DecisionInvalidRequestException::class, false],
    'rate limit' => [429, DecisionRateLimitException::class, true],
    'overloaded' => [503, DecisionTransientException::class, true],
    'request timeout' => [504, DecisionTransientException::class, true],
]);

it('classifies Basal network failures as transient', function (): void {
    $driver = DecisionDriverRegistry::default()->makeDriver(
        'basal',
        decisionBasalFeatureConfig(),
        new DecisionBasalFailingHttpClient,
        new EventDispatcher,
    );

    expect(fn () => $driver->handle(decisionBasalFeatureRequest()))
        ->toThrow(DecisionTransientException::class, 'network request failed');
});

function decisionBasalFeatureConfig(): DecisionConfig
{
    return new DecisionConfig(
        driver: 'basal',
        apiUrl: 'http://127.0.0.1:8000',
        endpoint: '/v1/systemone',
        model: 'basal-3.0-mini',
    );
}

function decisionBasalFeatureRequest(): DecisionRequest
{
    return new DecisionRequest('state', Questions::of(new Noul('safe')));
}

final class DecisionBasalFailingHttpClient implements CanSendHttpRequests
{
    #[Override]
    public function send(HttpRequest $request): PendingHttpResponse
    {
        throw new HttpRequestException('network failed', request: $request);
    }
}
