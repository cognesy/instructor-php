<?php declare(strict_types=1);

namespace Cognesy\Agents\Tests\Unit\Agent;

use Cognesy\Agents\Builder\AgentBuilder;
use Cognesy\Agents\Capability\Core\UseDriver;
use Cognesy\Agents\Data\AgentState;
use Cognesy\Agents\Drivers\Testing\FakeAgentDriver;
use Cognesy\Messages\Messages;
use Cognesy\Agents\Data\AgentStep;
use Cognesy\Agents\Drivers\CanUseTools;
use Cognesy\Agents\Tool\Tools\FakeTool;
use Cognesy\Agents\Capability\Core\UseTools;
use Cognesy\Agents\Drivers\Testing\ScenarioStep;
use Cognesy\Agents\Enums\ExecutionStatus;
use RuntimeException;
use DateTimeImmutable;

it('records step timing data on completed steps', function () {
    $agent = AgentBuilder::base()
        ->withCapability(new UseDriver(FakeAgentDriver::fromResponses('done')))
        ->build();

    $state = AgentState::empty()->withMessages(Messages::fromString('ping'));

    $startedBefore = new DateTimeImmutable();
    $finalState = $agent->execute($state);
    $result = $finalState->lastStepExecution();

    expect($result)->not->toBeNull();

    $startedAt = $finalState->lastStepStartedAt();
    $completedAt = $finalState->lastStepCompletedAt();

    expect($startedAt)->not->toBeNull();
    expect($completedAt)->not->toBeNull();

    $startedBeforeFloat = (float) $startedBefore->format('U.u');
    $startedAtFloat = (float) $startedAt->format('U.u');
    $completedAtFloat = (float) $completedAt->format('U.u');

    expect($startedAtFloat)->toBeGreaterThanOrEqual($startedBeforeFloat)
        ->and($completedAtFloat)->toBeGreaterThanOrEqual($startedAtFloat);
});

/** Reads the clock, then waits for it to tick so that any later reading is strictly greater. */
function clockReadingBeforeNextTick(): float {
    $reading = (float) (new DateTimeImmutable())->format('U.u');
    while ((float) (new DateTimeImmutable())->format('U.u') <= $reading) {
        continue;
    }
    return $reading;
}

it('starts timing every completed step before its driver runs', function () {
    $driver = new class implements CanUseTools {
        /** @var list<float> */
        public array $enteredAt = [];

        public function useTools(AgentState $state): AgentState {
            $this->enteredAt[] = clockReadingBeforeNextTick();
            $state = $state->withCurrentStep(AgentStep::empty());
            return match (count($this->enteredAt)) {
                1 => $state->withExecutionContinued(),
                default => $state,
            };
        }
    };
    $agent = AgentBuilder::base()->withCapability(new UseDriver($driver))->build();
    $final = $agent->execute(AgentState::empty());

    expect($final->stepExecutions()->count())->toBe(2);
    foreach ($final->stepExecutions()->all() as $index => $step) {
        expect((float) $step->startedAt()->format('U.u'))->toBeLessThanOrEqual($driver->enteredAt[$index])
            ->and((float) $step->completedAt()->format('U.u'))->toBeGreaterThan($driver->enteredAt[$index]);
    }
    expect($final->withExecutionCompleted()->stepExecutions()->count())->toBe(2);
});

it('includes a failed driver call exactly once', function () {
    $driver = new class implements CanUseTools {
        public float $enteredAt = 0.0;

        public function useTools(AgentState $state): AgentState {
            $this->enteredAt = clockReadingBeforeNextTick();
            throw new RuntimeException('inference failed');
        }
    };
    $agent = AgentBuilder::base()->withCapability(new UseDriver($driver))->build();
    $final = $agent->execute(AgentState::empty());

    expect($final->stepExecutions()->count())->toBe(1)
        ->and((float) $final->lastStepStartedAt()?->format('U.u'))->toBeLessThanOrEqual($driver->enteredAt)
        ->and((float) $final->lastStepCompletedAt()?->format('U.u'))->toBeGreaterThan($driver->enteredAt)
        ->and($final->status())->toBe(ExecutionStatus::Failed)
        ->and($final->withExecutionCompleted()->stepExecutions()->count())->toBe(1);
});

it('includes tool calls in the recorded step', function (bool $fails) {
    $calledAt = 0.0;
    $tool = new FakeTool('wait', 'Controlled call', function () use ($fails, &$calledAt): string {
        $calledAt = clockReadingBeforeNextTick();
        if ($fails) {
            throw new RuntimeException('tool failed');
        }
        return 'done';
    });
    $agent = AgentBuilder::base()
        ->withCapability(new UseTools($tool))
        ->withCapability(new UseDriver(FakeAgentDriver::fromSteps(
            ScenarioStep::toolCall('wait'),
            ScenarioStep::final('done'),
        )))
        ->build();
    $final = $agent->execute(AgentState::empty());
    $steps = $final->stepExecutions()->all();

    expect((float) $steps[0]->startedAt()->format('U.u'))->toBeLessThanOrEqual($calledAt)
        ->and((float) $steps[0]->completedAt()->format('U.u'))->toBeGreaterThan($calledAt)
        ->and($final->withExecutionCompleted()->stepExecutions()->count())->toBe(count($steps));
})->with([false, true]);

it('preserves active timing across serialization and result attachment', function () {
    $state = AgentState::empty()->withCurrentStepStarted();
    $before = $state->toArray()['execution']['currentStepStartedAt'];
    $restored = AgentState::fromArray($state->toArray())
        ->withCurrentStepStarted()
        ->withCurrentStep(AgentStep::empty());

    expect($restored->toArray()['execution']['currentStepStartedAt'])->toBe($before);
    $completed = $restored->withCurrentStepCompleted();
    expect($completed->lastStepStartedAt()?->format('Y-m-d\TH:i:s.uP'))->toBe($before)
        ->and($completed->toArray()['execution']['currentStepStartedAt'])->toBeNull()
        ->and($completed->withCurrentStepCompleted()->stepExecutions()->count())->toBe(1);
});
