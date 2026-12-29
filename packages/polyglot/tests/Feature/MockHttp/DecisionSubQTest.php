<?php

declare(strict_types=1);

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Http\Drivers\Mock\MockHttpDriver;
use Cognesy\Polyglot\Decision\Answers\ChoiceAnswer;
use Cognesy\Polyglot\Decision\Answers\NoulAnswer;
use Cognesy\Polyglot\Decision\Answers\ScoreAnswer;
use Cognesy\Polyglot\Decision\Collections\ChoiceOptions;
use Cognesy\Polyglot\Decision\Collections\Questions;
use Cognesy\Polyglot\Decision\Collections\ScoreLevels;
use Cognesy\Polyglot\Decision\Config\DecisionConfig;
use Cognesy\Polyglot\Decision\Config\DecisionRetryPolicy;
use Cognesy\Polyglot\Decision\Creation\DecisionDriverRegistry;
use Cognesy\Polyglot\Decision\Data\ChoiceOption;
use Cognesy\Polyglot\Decision\Data\DecisionRequest;
use Cognesy\Polyglot\Decision\Data\JsonContent;
use Cognesy\Polyglot\Decision\DecisionRuntime;
use Cognesy\Polyglot\Decision\Exceptions\DecisionAccessException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionAuthenticationException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionInvalidRequestException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionProviderException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionRateLimitException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionTransientException;
use Cognesy\Polyglot\Decision\Models\DecisionPrimitiveSupport;
use Cognesy\Polyglot\Decision\Models\ModelCatalog;
use Cognesy\Polyglot\Decision\Questions\Choice;
use Cognesy\Polyglot\Decision\Questions\Noul;
use Cognesy\Polyglot\Decision\Questions\Score;
use Cognesy\Polyglot\Support\Retry\CanDelayRetries;

it('executes a mixed typed Decision through the SubQ HTTP driver', function () {
    $mock = new MockHttpDriver;
    $mock->on()
        ->post('https://api.example.test/v1/systemone')
        ->header('Authorization', 'Bearer synthetic-subq-key')
        ->header('Content-Type', 'application/json')
        ->withJsonSubset(['model' => 'subq-snap-1.3'])
        ->times(1)
        ->replyJson(
            decisionSubQFeatureResponseJson(),
            headers: ['x-request-id' => 'req_proxy_subq_7'],
        );
    $http = (new HttpClientBuilder)->withDriver($mock)->create();
    $driver = DecisionDriverRegistry::default()->makeDriver(
        'subq',
        decisionSubQFeatureConfig(),
        $http,
        new EventDispatcher,
    );

    $response = $driver->handle(decisionSubQFeatureRequest());

    expect($response->answers()->noul('urgent'))->toBeInstanceOf(NoulAnswer::class)
        ->and($response->answers()->choice('route'))->toBeInstanceOf(ChoiceAnswer::class)
        ->and($response->answers()->score('impact'))->toBeInstanceOf(ScoreAnswer::class)
        ->and($response->answers()->choice('route')->value())->toBe('technical')
        ->and($response->answers()->score('impact')->value())->toBe(1.2)
        ->and($response->usage()->toArray())->toBe(['input' => 477, 'output' => 0])
        ->and($response->providerRequestId()->toString())->toBe('req_proxy_subq_7')
        ->and($mock->getReceivedRequests())->toHaveCount(1);
});

it('classifies SubQ HTTP failures without leaking provider or request bodies', function (
    int $status,
    string $exceptionClass,
    bool $retriable,
) {
    $mock = new MockHttpDriver;
    $mock->on()
        ->post('https://api.example.test/v1/systemone')
        ->replyJson(
            ['detail' => ['error_type' => 'provider_error', 'message' => 'provider-body-sentinel']],
            status: $status,
        );
    $http = (new HttpClientBuilder)->withDriver($mock)->create();
    $driver = DecisionDriverRegistry::default()->makeDriver(
        'subq',
        decisionSubQFeatureConfig(),
        $http,
        new EventDispatcher,
    );

    try {
        $driver->handle(decisionSubQFeatureRequest());
        test()->fail('Expected the SubQ driver to reject the HTTP failure.');
    } catch (DecisionProviderException $exception) {
        expect($exception)->toBeInstanceOf($exceptionClass)
            ->and($exception->statusCode)->toBe($status)
            ->and($exception->isRetriable())->toBe($retriable)
            ->and($exception->getMessage())->not->toContain('provider-body-sentinel')
            ->and($exception->getMessage())->not->toContain('synthetic-subq-key')
            ->and($exception->getMessage())->not->toContain('checkout is unavailable');
    }
})->with([
    'authentication' => [401, DecisionAuthenticationException::class, false],
    'insufficient credits' => [402, DecisionAccessException::class, false],
    'forbidden model' => [403, DecisionAccessException::class, false],
    'invalid request' => [422, DecisionInvalidRequestException::class, false],
    'rate limit' => [429, DecisionRateLimitException::class, true],
    'overloaded' => [529, DecisionTransientException::class, true],
]);

it('retries a SubQ 529 once through the lazy Decision runtime and respects bounded Retry-After', function () {
    $mock = new MockHttpDriver;
    $mock->on()
        ->post('https://api.example.test/v1/systemone')
        ->times(1)
        ->replyJson(
            ['detail' => ['error_type' => 'overloaded_error', 'message' => 'overloaded']],
            status: 529,
            headers: ['Retry-After' => '3'],
        );
    $mock->on()
        ->post('https://api.example.test/v1/systemone')
        ->times(1)
        ->replyJson(decisionSubQFeatureResponseJson());
    $http = (new HttpClientBuilder)->withDriver($mock)->create();
    $delay = new DecisionSubQFeatureDelay;
    $runtime = DecisionRuntime::fromConfig(
        decisionSubQFeatureConfig(),
        events: new EventDispatcher,
        httpClient: $http,
        retryDelay: $delay,
    );

    $response = $runtime->create(
        decisionSubQFeatureRequest()->withRetryPolicy(
            new DecisionRetryPolicy(maxAttempts: 2, baseDelayMs: 50, maxDelayMs: 5_000, jitter: 'none'),
        ),
    )->response();

    expect($response->answers()->noul('urgent')->probability())->toBe(0.92)
        ->and($delay->delaysMs)->toBe([3_000])
        ->and($mock->getReceivedRequests())->toHaveCount(2);
});

it('loads bundled SubQ Decision preset and Snap model catalog records', function () {
    $preset = DecisionConfig::fromPreset('subq');
    $catalog = ModelCatalog::discover();
    $pinned = $catalog->find('subq', 'subq-snap-1.3');
    $alias = $catalog->find('subq', 'subq-snap-latest');

    expect(DecisionConfig::presetNames())->toContain('subq')
        ->and($preset->driver)->toBe('subq')
        ->and($preset->apiUrl)->toBe('https://api.subq.ai/v1')
        ->and($preset->endpoint)->toBe('/systemone')
        ->and($preset->model)->toBe('subq-snap-1.3')
        ->and($pinned->maxRequestTokens)->toBe(393216)
        ->and($pinned->capabilities->choice)->toBe(DecisionPrimitiveSupport::Native)
        ->and($pinned->capabilities->noul)->toBe(DecisionPrimitiveSupport::Native)
        ->and($pinned->capabilities->score)->toBe(DecisionPrimitiveSupport::Native)
        ->and($alias->model)->toBe('subq-snap-latest')
        ->and($alias->maxRequestTokens)->toBe(393216);
});

function decisionSubQFeatureConfig(): DecisionConfig
{
    return new DecisionConfig(
        driver: 'subq',
        apiUrl: 'https://api.example.test/v1',
        apiKey: 'synthetic-subq-key',
        endpoint: '/systemone',
        model: 'subq-snap-1.3',
    );
}

function decisionSubQFeatureRequest(): DecisionRequest
{
    return new DecisionRequest(
        input: JsonContent::from('Customer reports checkout is unavailable.'),
        questions: Questions::of(
            new Noul('urgent', JsonContent::from('Requires immediate paging?')),
            new Choice('route', ChoiceOptions::of(
                new ChoiceOption('billing'),
                new ChoiceOption('technical'),
            )),
            new Score('impact', ScoreLevels::of('low', 'medium', 'high')),
        ),
    );
}

function decisionSubQFeatureResponseJson(): array
{
    return [
        'model' => 'subq-snap-1.3',
        'answers' => [
            'urgent' => ['type' => 'noul', 'noul' => 0.92],
            'route' => [
                'type' => 'choice',
                'choice' => 'technical',
                'confidence' => 0.86,
                'probabilities' => ['billing' => 0.14, 'technical' => 0.86],
            ],
            'impact' => [
                'type' => 'score',
                'score' => 1.2,
                'confidence' => 0.72,
                'probabilities' => (object) ['0' => 0.1, '1' => 0.6, '2' => 0.3],
                'legend' => (object) ['0' => 'low', '1' => 'medium', '2' => 'high'],
            ],
        ],
        'usage' => ['input_tokens' => 477, 'output_tokens' => 0],
    ];
}

final class DecisionSubQFeatureDelay implements CanDelayRetries
{
    /** @var list<int> */
    public array $delaysMs = [];

    #[Override]
    public function delay(int $milliseconds): void
    {
        $this->delaysMs[] = $milliseconds;
    }
}
