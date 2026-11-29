<?php declare(strict_types=1);

namespace Cognesy\Agents\Tests\Unit\Agent;

use Cognesy\Agents\Continuation\StopReason;
use Cognesy\Agents\Continuation\StopSignal;
use Cognesy\Agents\Data\AgentState;
use Cognesy\Agents\Data\AgentStep;
use Cognesy\Agents\Data\AgentStepId;
use Cognesy\Agents\Enums\ExecutionStatus;
use Cognesy\Agents\Exceptions\AgentException;
use Cognesy\Messages\Message;
use Cognesy\Messages\Messages;
use Stringable;
use Cognesy\Polyglot\Inference\Data\InferenceResponse;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;

it('appends a user message to the default section', function (string|Stringable|Message $input) {
    $state = AgentState::empty();

    $next = $state->withUserMessage($input);

    $messages = $next->messages()->all();
    expect($messages)->toHaveCount(1)
        ->and($messages[0]->role()->value)->toBe('user')
        ->and($messages[0]->content()->toString())->toBe('Hello')
        ->and($state->messages()->count())->toBe(0);
})->with([
    'string' => 'Hello',
    'message' => fn () => Message::asUser('Hello'),
    'stringable' => fn () => new class implements Stringable {
        public function __toString(): string {
            return 'Hello';
        }
    },
]);

it('provides a fresh continuation without starting an execution', function () {
    $state = AgentState::empty();
    $continuation = $state->executionContinuation();

    expect($continuation->shouldStop())->toBeFalse()
        ->and($continuation->stopSignals()->hasAny())->toBeFalse()
        ->and($continuation->isContinuationRequested())->toBeFalse()
        ->and($state->status())->toBeNull()
        ->and($state->hasCurrentExecution())->toBeFalse();
});

it('resets execution state for continuation', function () {
    $stepId = new AgentStepId('00000000-0000-4000-8000-000000000001');
    $step = new AgentStep(
        inferenceResponse: new InferenceResponse(usage: new InferenceUsage(1, 2, 0, 0, 0)),
        id: $stepId,
    );
    $state = AgentState::empty()
        ->withMessages(Messages::fromString('First'))
        ->withCurrentStep($step)
        ->withExecutionCompleted();
    $state = $state->with(context: $state->context()->withSystemPrompt('You are a test agent'));

    $continued = $state->forNextExecution();

    // After forContinuation(), the state is "between executions" (no active execution)
    expect($continued->status())->toBeNull()
        ->and($continued->hasCurrentExecution())->toBeFalse()
        ->and($continued->stepCount())->toBe(0)
        ->and($continued->currentStep())->toBeNull()
        ->and($continued->usage()->total())->toBe(0)
        ->and($continued->context()->systemPrompt())->toBe('You are a test agent')
        ->and($continued->messages()->count())->toBe(1);
});

it('records a step result and sets currentStep', function () {
    $state = AgentState::empty();
    $stepId = new AgentStepId('00000000-0000-4000-8000-000000000001');
    $step = new AgentStep(id: $stepId);
    $next = $state->withCurrentStep($step)->withExecutionCompleted();

    expect($next->currentStep())->toBeNull()
        ->and($next->stepCount())->toBe(1)
        ->and($next->steps()->lastStep())->toBe($step);
});

it('fails with an error and records a failure step', function () {
    $state = AgentState::empty()
        ->withMessages(Messages::fromString('hi'))
        ->withCurrentStep(new AgentStep(id: new AgentStepId('00000000-0000-4000-8000-000000000001')));
    $error = AgentException::fromError(new \RuntimeException('boom'));

    $failed = $state->withFailure($error);
    $lastStep = $failed->steps()->lastStep();

    expect($failed->status())->toBe(ExecutionStatus::Failed)
        ->and($lastStep)->not->toBeNull()
        ->and($lastStep?->hasErrors())->toBeTrue();
});

it('uses the highest-priority stop signal for terminal execution status', function () {
    $state = AgentState::empty()
        ->withCurrentStep(new AgentStep(id: new AgentStepId('00000000-0000-4000-8000-000000000002')))
        ->withStopSignal(new StopSignal(
            reason: StopReason::Completed,
            message: 'step finished',
            source: 'AfterStepHook',
        ))
        ->withStopSignal(new StopSignal(
            reason: StopReason::UserRequested,
            message: 'cancelled by user',
            source: 'OnStopHook',
        ))
        ->withExecutionCompleted();

    expect($state->status())->toBe(ExecutionStatus::Stopped)
        ->and($state->stopReason())->toBe(StopReason::UserRequested)
        ->and($state->stopSource())->toBe('OnStopHook');
});

it('prefers a higher-priority execution stop signal over an archived step signal', function () {
    $state = AgentState::empty()
        ->withCurrentStep(new AgentStep(id: new AgentStepId('00000000-0000-4000-8000-000000000003')))
        ->withStopSignal(new StopSignal(
            reason: StopReason::Completed,
            message: 'step finished',
            source: 'ArchivedStepHook',
        ))
        ->withCurrentStepCompleted()
        ->withStopSignal(new StopSignal(
            reason: StopReason::UserRequested,
            message: 'cancelled before next step',
            source: 'CheckpointHook',
        ))
        ->withExecutionCompleted();

    expect($state->status())->toBe(ExecutionStatus::Stopped)
        ->and($state->stopReason())->toBe(StopReason::UserRequested)
        ->and($state->stopSource())->toBe('CheckpointHook');
});
