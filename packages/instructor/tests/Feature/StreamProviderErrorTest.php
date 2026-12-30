<?php declare(strict_types=1);

use Cognesy\Http\Creation\HttpClientBuilder;
use Cognesy\Instructor\Enums\OutputMode;
use Cognesy\Instructor\Extras\Sequence\Sequence;
use Cognesy\Instructor\StructuredOutput;
use Cognesy\Polyglot\Inference\Exceptions\ProviderTransientException;

final class StreamProviderErrorItem
{
    public int $x;
}

it('raises a provider error instead of returning an object built from a cut-off answer', function (string $method) {
    // The text so far already parses into a one-item list, so the loss would go unnoticed.
    $http = (new HttpClientBuilder)->withMock(fn ($mock) => $mock->on()
        ->post('https://api.openai.com/v1/chat/completions')
        ->replySSEFromJson([
            ['choices' => [['delta' => ['content' => '{"list":[{"x":1}']]]],
            ['error' => ['message' => 'The model stopped.', 'type' => 'server_error']],
        ], addDone: false))->create();
    $output = (new StructuredOutput)
        ->withRuntime(makeStructuredRuntime(httpClient: $http, llmDriver: 'openai', outputMode: OutputMode::Json))
        ->with(messages: 'Extract list of items', responseModel: Sequence::of(StreamProviderErrorItem::class), model: 'gpt-4o-mini')
        ->withStreaming(true);

    match ($method) {
        'get' => $output->get(),
        'finalValue' => $output->stream()->finalValue(),
        'sequence' => iterator_to_array($output->stream()->sequence()),
    };
})->with(['get', 'finalValue', 'sequence'])->throws(ProviderTransientException::class, 'The model stopped.');
