<?php declare(strict_types=1);

use Cognesy\Agents\AgentLoop;
use Cognesy\Agents\Collections\Tools;
use Cognesy\Agents\Data\AgentState;
use Cognesy\Agents\Drivers\Testing\FakeAgentDriver;
use Cognesy\Agents\Events\AgentExecutionCompleted;
use Cognesy\Agents\Events\AgentExecutionStarted;
use Cognesy\Agents\Events\AgentStepCompleted;
use Cognesy\Agents\Events\AgentStepStarted;
use Cognesy\Agents\Interception\PassThroughInterceptor;
use Cognesy\Agents\Tool\ToolExecutor;
use Cognesy\Events\Contracts\CanCheckListeners;
use Cognesy\Events\Contracts\CanHandleEvents;
use Cognesy\Events\Dispatchers\EventDispatcher;

/** Records every dispatched event class; reports listeners only for the given classes. */
final class SelectiveRecordingDispatcher implements CanHandleEvents, CanCheckListeners
{
    /** @var list<class-string> */
    public array $dispatched = [];

    /** @param list<class-string> $wanted */
    public function __construct(private readonly array $wanted) {}

    public function dispatch(object $event): object {
        $this->dispatched[] = $event::class;
        return $event;
    }

    public function hasListenersFor(string $eventClass): bool {
        return in_array($eventClass, $this->wanted, true);
    }

    public function addListener(string $name, callable $listener, int $priority = 0): void {}
    public function wiretap(callable $listener): void {}
    public function getListenersForEvent(object $event): iterable { return []; }
}

function loopWithEvents(CanHandleEvents $events): AgentLoop {
    $tools = new Tools();
    $interceptor = new PassThroughInterceptor();
    return new AgentLoop(
        tools: $tools,
        toolExecutor: new ToolExecutor($tools, events: $events, interceptor: $interceptor),
        driver: FakeAgentDriver::fromResponses('done'),
        events: $events,
        interceptor: $interceptor,
    );
}

it('does not build the events that carry the conversation when nobody listens to them', function () {
    $events = new SelectiveRecordingDispatcher(wanted: []);
    loopWithEvents($events)->execute(AgentState::empty()->withUserMessage('hello'));

    expect($events->dispatched)->not->toContain(AgentExecutionStarted::class)
        ->and($events->dispatched)->not->toContain(AgentStepStarted::class)
        ->and($events->dispatched)->toContain(AgentStepCompleted::class)
        ->and($events->dispatched)->toContain(AgentExecutionCompleted::class);
});

it('decides separately for each event', function () {
    $events = new SelectiveRecordingDispatcher(wanted: [AgentStepStarted::class]);
    loopWithEvents($events)->execute(AgentState::empty()->withUserMessage('hello'));

    expect($events->dispatched)->toContain(AgentStepStarted::class)
        ->and($events->dispatched)->not->toContain(AgentExecutionStarted::class);
});

it('gives the whole conversation to a listener added after the loop was built', function () {
    $events = new EventDispatcher();
    $loop = loopWithEvents($events);
    $payloads = [];
    $loop->onEvent(AgentStepStarted::class, static function (AgentStepStarted $event) use (&$payloads): void {
        $payloads[] = $event->messages;
    });
    $loop->execute(AgentState::empty()->withUserMessage('hello'));

    expect($payloads)->toHaveCount(1)
        ->and($payloads[0][0]['role'])->toBe('user')
        ->and(json_encode($payloads[0]))->toContain('hello');
});
