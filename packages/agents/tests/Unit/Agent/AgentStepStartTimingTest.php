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

it('includes driver waits in every completed step', function () {
    $driver = new class implements CanUseTools {
        public int $calls = 0;

        public function useTools(AgentState $state): AgentState {
            usleep(20_000);
            $state = $state->withCurrentStep(AgentStep::empty());
            return match (++$this->calls) {
                1 => $state->withExecutionContinued(),
                default => $state,
            };
        }
    };
    $agent = AgentBuilder::base()->withCapability(new UseDriver($driver))->build();
    $final = $agent->execute(AgentState::empty());

    expect($final->stepExecutions()->count())->toBe(2);
    foreach ($final->stepExecutions()->all() as $step) {
        expect($step->duration())->toBeGreaterThanOrEqual(0.020);
    }
    expect($final->withExecutionCompleted()->stepExecutions()->count())->toBe(2);
});

it('includes a failed driver wait exactly once', function () {
    $driver = new class implements CanUseTools {
        public function useTools(AgentState $state): AgentState {
            usleep(20_000);
            throw new RuntimeException('inference failed');
        }
    };
    $agent = AgentBuilder::base()->withCapability(new UseDriver($driver))->build();
    $final = $agent->execute(AgentState::empty());

    expect($final->stepExecutions()->count())->toBe(1)
        ->and($final->lastStepDuration())->toBeGreaterThanOrEqual(0.020)
        ->and($final->status())->toBe(ExecutionStatus::Failed)
        ->and($final->withExecutionCompleted()->stepExecutions()->count())->toBe(1);
});

it('includes tool waits in the recorded step', function (bool $fails) {
    $tool = new FakeTool('wait', 'Controlled wait', function () use ($fails): string {
        usleep(20_000);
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

    expect($steps[0]->duration())->toBeGreaterThanOrEqual(0.020)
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
