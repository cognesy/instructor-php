<?php declare(strict_types=1);

use Cognesy\Agents\Collections\StepExecutions;
use Cognesy\Agents\Continuation\ExecutionContinuation;
use Cognesy\Agents\Data\{AgentState, AgentStep, ExecutionState, StepExecution, StepMessageTable};
use Cognesy\Messages\Message;
use Cognesy\Messages\Messages;

/** A run whose every step reads the whole conversation so far and adds a call and a result to it. */
function conversationRun(int $steps): ExecutionState {
    $conversation = Messages::fromString('Read all files');
    $executions = [];
    for ($i = 0; $i < $steps; $i++) {
        $output = new Messages(Message::asAssistant("Reading file {$i}"));
        $history = $output->appendMessage(Message::asUser(str_repeat("result {$i} ", 40)));
        $step = new AgentStep(inputMessages: $conversation, outputMessages: $output, historyMessages: $history);
        $now = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
        $executions[] = new StepExecution($step, ExecutionContinuation::fresh(), $now, $now);
        $conversation = $conversation->appendMessages(new Messages(...array_map(
            static fn(Message $message): Message => $message->withMetadata('step_id', $step->id()->value),
            $history->all(),
        )));
    }

    return ExecutionState::fresh()->with(stepExecutions: new StepExecutions($executions));
}

function throughJson(array $data): array {
    return json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<array<string, array>> every step's messages, written out in full */
function messagesPerStep(ExecutionState $execution): array {
    return array_map(static fn(StepExecution $item): array => [
        'input' => $item->step()->inputMessages()->toArray(),
        'output' => $item->step()->outputMessages()->toArray(),
        'history' => $item->step()->historyMessages()->toArray(),
    ], $execution->stepExecutions()->all());
}

it('restores every message of every step', function () {
    $execution = conversationRun(6);
    $restored = ExecutionState::fromArray(throughJson($execution->toArray()));

    expect(messagesPerStep($restored))->toBe(messagesPerStep($execution))
        ->and($restored->toArray())->toBe($execution->toArray());
});

it('restores the messages of a step still in progress', function () {
    $current = new AgentStep(inputMessages: Messages::fromString('question'), outputMessages: Messages::fromString('answer', 'assistant'));
    $state = AgentState::empty()->with(execution: conversationRun(2)->withCurrentStep($current));
    $restored = AgentState::fromArray(throughJson($state->toArray()));

    expect($restored->currentStep()->inputMessages()->toArray())->toBe($current->inputMessages()->toArray())
        ->and($restored->currentStep()->outputMessages()->toArray())->toBe($current->outputMessages()->toArray());
});

it('saves twice the steps in about twice the space', function () {
    $size = static fn(int $steps): int => strlen(json_encode(conversationRun($steps)->toArray(), JSON_THROW_ON_ERROR));

    // Writing each step's input in full gives a ratio close to 4.
    expect($size(80) / $size(40))->toBeLessThan(2.4);
});

it('does not grow when the conversation was reloaded between steps', function () {
    $execution = conversationRun(5);
    $rows = count($execution->toArray()['messages']);
    $reloadedInput = Messages::fromArray(throughJson($execution->stepExecutions()->last()->step()->inputMessages()->toArray()));
    $resumed = ExecutionState::fromArray(throughJson($execution->toArray()))
        ->withCurrentStep(new AgentStep(inputMessages: $reloadedInput));

    expect($resumed->toArray()['messages'])->toHaveCount($rows);
});

it('keeps a tagged copy of a message apart from the original', function () {
    $original = Message::asAssistant('hello');
    $step = new AgentStep(
        inputMessages: new Messages($original->withMetadata('is_trace', true)),
        outputMessages: new Messages($original),
    );
    $restored = ExecutionState::fromArray(throughJson(ExecutionState::fresh()->withCurrentStep($step)->toArray()))->currentStep();

    expect($restored->inputMessages()->first()->metadata()->get('is_trace'))->toBeTrue()
        ->and($restored->outputMessages()->first()->metadata()->get('is_trace'))->toBeNull();
});

it('reads executions saved with every step carrying its messages in full', function () {
    $execution = conversationRun(4);
    $earlierFormat = $execution->toArray();
    unset($earlierFormat['messages']);
    $earlierFormat['stepExecutions'] = $execution->stepExecutions()->toArray();
    expect($earlierFormat['stepExecutions'][3]['step']['inputMessages'])->toHaveCount(7);

    expect(messagesPerStep(ExecutionState::fromArray(throughJson($earlierFormat))))->toBe(messagesPerStep($execution));
});

it('rejects a step that points at a message its execution does not store', function () {
    $data = conversationRun(2)->toArray();
    $data['messages'] = array_slice($data['messages'], 0, 1);

    ExecutionState::fromArray($data);
})->throws(InvalidArgumentException::class, 'Serialized step refers to message');

it('stores a message shared by several steps once', function () {
    $shared = Messages::fromString('shared');
    $table = StepMessageTable::forSteps(new AgentStep(inputMessages: $shared), new AgentStep(inputMessages: $shared));

    expect($table->toArray())->toHaveCount(1)
        ->and($table->positionsOf($shared))->toBe([0]);
});
