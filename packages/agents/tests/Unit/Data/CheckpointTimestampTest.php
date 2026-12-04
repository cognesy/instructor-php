<?php declare(strict_types=1);

use Cognesy\Agents\Collections\StepExecutions;
use Cognesy\Agents\Continuation\ExecutionContinuation;
use Cognesy\Agents\Data\{AgentState, AgentStep, ExecutionState, StepExecution, ToolExecution};
use Cognesy\Messages\ToolCall;
use Cognesy\Utils\Result\Result;

it('preserves subsecond checkpoint timestamps and completed step duration', function () {
    $start = new DateTimeImmutable('2026-01-01T00:00:00.123456+00:00');
    $end = new DateTimeImmutable('2026-01-01T00:00:00.123987+00:00');
    $step = new StepExecution(AgentStep::empty(), ExecutionContinuation::fresh(), $start, $end);
    $execution = ExecutionState::fresh()->with(startedAt: $start, completedAt: $end,
        currentStepStartedAt: $start, stepExecutions: new StepExecutions([$step]));
    $state = new AgentState(createdAt: $start, updatedAt: $end, execution: $execution);
    $saved = AgentState::fromArray(json_decode(json_encode($state->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));

    expect($saved->createdAt()->format('U.u'))->toBe($start->format('U.u'))
        ->and($saved->updatedAt()->format('U.u'))->toBe($end->format('U.u'))
        ->and($saved->execution()->startedAt()->format('U.u'))->toBe($start->format('U.u'))
        ->and($saved->execution()->completedAt()->format('U.u'))->toBe($end->format('U.u'))
        ->and($saved->stepExecutions()->last()->duration())->toBe($step->duration())
        ->and($saved->toArray())->toBe($state->toArray());
});

it('preserves tool execution timestamp precision', function () {
    $start = new DateTimeImmutable('2026-01-01T00:00:00.123456+00:00');
    $end = new DateTimeImmutable('2026-01-01T00:00:00.123987+00:00');
    $tool = new ToolExecution(new ToolCall('write'), Result::success('ok'), $start, $end);
    $saved = ToolExecution::fromArray($tool->toArray());
    expect($saved->startedAt()->format('U.u'))->toBe($start->format('U.u'))
        ->and($saved->completedAt()->format('U.u'))->toBe($end->format('U.u'));
});
