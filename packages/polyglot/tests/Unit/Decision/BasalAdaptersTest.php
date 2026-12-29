<?php

declare(strict_types=1);

use Cognesy\Http\Data\HttpResponse;
use Cognesy\Polyglot\Decision\Collections\ChoiceOptions;
use Cognesy\Polyglot\Decision\Collections\Questions;
use Cognesy\Polyglot\Decision\Collections\ScoreLevels;
use Cognesy\Polyglot\Decision\Config\DecisionConfig;
use Cognesy\Polyglot\Decision\Data\ChoiceOption;
use Cognesy\Polyglot\Decision\Data\DecisionRequest;
use Cognesy\Polyglot\Decision\Data\DecisionResponse;
use Cognesy\Polyglot\Decision\Data\JsonContent;
use Cognesy\Polyglot\Decision\Drivers\Basal\BasalRequestAdapter;
use Cognesy\Polyglot\Decision\Drivers\Basal\BasalResponseAdapter;
use Cognesy\Polyglot\Decision\Exceptions\DecisionInvalidRequestException;
use Cognesy\Polyglot\Decision\Exceptions\DecisionResponseException;
use Cognesy\Polyglot\Decision\Questions\Choice;
use Cognesy\Polyglot\Decision\Questions\Noul;
use Cognesy\Polyglot\Decision\Questions\Score;

// Recorded on 2026-12-29 from basal-engine 3.0.7 serving basal-omni-2.0-nano (edge Q8).
const BASAL_LIVE_RESPONSE = __DIR__.'/../../Fixtures/Decision/basal-live-response.json';

it('renders System One requests for open and key-protected Basal servers', function (): void {
    $open = basalRequestAdapter()->toHttpClientRequest(basalRequest());
    $protected = basalRequestAdapter('test-key')->toHttpClientRequest(basalRequest());
    $body = $open->body()->toArray();

    expect($open->url())->toBe('http://127.0.0.1:8000/v1/systemone')
        ->and($open->method())->toBe('POST')
        ->and($open->headers())->not->toHaveKey('Authorization')
        ->and($protected->headers()['Authorization'])->toBe('Bearer test-key')
        ->and($body['model'])->toBe('basal-3.0-mini')
        ->and($body['questions']['team']['criteria'])->toBe(['billing' => 'Payments and refunds', 'shipping' => null])
        ->and($body['questions']['urgency']['criteria'])->toBe(['can wait', 'this week', 'today']);
});

it('accepts up to 255 Score levels and rejects more before HTTP', function (int $levels, bool $accepted): void {
    $request = basalScoreRequest(...array_map(static fn (int $level): string => "Level {$level}", range(1, $levels)));
    $render = fn () => basalRequestAdapter()->toHttpClientRequest($request);

    match ($accepted) {
        true => expect($render()->body()->toArray()['questions']['scale']['criteria'])->toHaveCount($levels),
        false => expect($render)->toThrow(InvalidArgumentException::class, 'between 2 and 255 levels'),
    };
})->with([[11, true], [255, true], [256, false]]);

it('requires text Score levels because Basal returns the legend as text', function (): void {
    $request = basalScoreRequest('low', JsonContent::object(['level' => 'high']));

    expect(fn () => basalRequestAdapter()->toHttpClientRequest($request))
        ->toThrow(DecisionInvalidRequestException::class, 'Score levels must be text');
});

it('decodes a recorded live Basal response', function (): void {
    $response = basalDecode(basalLiveBody());
    $answers = $response->answers();

    expect($response->model())->toBe('basal-omni-2.0-nano')
        ->and($answers->noul('refund')->probability())->toBe(0.996830403804779)
        ->and($answers->choice('team')->value())->toBe('billing')
        ->and($answers->choice('team')->confidence())->toBe(0.9995972514152527)
        ->and($answers->score('urgency')->value())->toBe(1.8546126373112202)
        ->and($answers->score('urgency')->legend()->toArray())->toBe(['can wait', 'this week', 'today'])
        ->and($response->usage()->toArray())->toBe(['input' => 257, 'output' => 0])
        ->and($response->providerRequestId()->toString())->toBe('req-1');
});

it('ignores answer fields that Basal server options add', function (string $question, array $extra): void {
    $body = basalLiveBody();
    foreach ($extra as $field => $value) {
        $body->answers->{$question}->{$field} = $value;
    }

    expect(basalDecode($body)->answers()->count())->toBe(3);
})->with([
    'second reading' => ['refund', ['reread' => true]],
    'review sample' => ['team', ['review' => true]],
    'answer set' => ['urgency', ['answer_set' => ['2'], 'coverage' => 0.9]],
]);

it('fails closed on Basal answers that break the contract', function (Closure $break, string $message): void {
    $body = basalLiveBody();
    $break($body);

    expect(fn () => basalDecode($body))->toThrow(DecisionResponseException::class, $message);
})->with([
    'question answered with an error' => [
        fn (stdClass $body) => $body->answers->team = (object) ['error' => 'bad question', 'code' => 'INVALID_REQUEST'],
        "answer 'team' type",
    ],
    'skipped question' => [fn (stdClass $body) => $body->answers->team = null, "answer 'team' must be an object"],
    'missing answer' => [function (stdClass $body): void { unset($body->answers->refund); }, 'answer IDs'],
    'missing probabilities' => [function (stdClass $body): void { unset($body->answers->team->probabilities); }, 'fields'],
    'score off its distribution' => [fn (stdClass $body) => $body->answers->urgency->score = 0.5, 'probability-weighted value'],
]);

function basalRequestAdapter(string $apiKey = ''): BasalRequestAdapter
{
    return new BasalRequestAdapter(new DecisionConfig(
        driver: 'basal',
        apiUrl: 'http://127.0.0.1:8000',
        apiKey: $apiKey,
        endpoint: '/v1/systemone',
        model: 'basal-3.0-mini',
    ));
}

function basalRequest(): DecisionRequest
{
    return new DecisionRequest(
        input: 'I was charged twice for order 1042 and want the second payment refunded today.',
        questions: Questions::of(
            new Noul('refund', 'Is the customer asking for a refund?'),
            new Choice('team', ChoiceOptions::of(
                new ChoiceOption('billing', 'Payments and refunds'),
                new ChoiceOption('shipping'),
            ), 'Which team should handle this?'),
            new Score('urgency', ScoreLevels::of('can wait', 'this week', 'today'), 'How urgent is this?'),
        ),
    );
}

function basalScoreRequest(string|JsonContent ...$levels): DecisionRequest
{
    return new DecisionRequest('state', Questions::of(new Score('scale', ScoreLevels::of(...$levels))));
}

function basalLiveBody(): stdClass
{
    return json_decode((string) file_get_contents(BASAL_LIVE_RESPONSE), associative: false, flags: JSON_THROW_ON_ERROR);
}

function basalDecode(stdClass $body): DecisionResponse
{
    return (new BasalResponseAdapter)->fromHttpResponse(
        HttpResponse::sync(
            200,
            ['content-type' => 'application/json', 'x-request-id' => 'req-1'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ),
        basalRequest(),
    );
}
