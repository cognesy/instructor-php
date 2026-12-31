<?php declare(strict_types=1);

namespace Cognesy\Agents;

use Cognesy\Agents\Collections\Tools;
use Cognesy\Agents\Context\Compilers\ConversationWithCurrentToolTrace;
use Cognesy\Agents\Continuation\AgentStopException;
use Cognesy\Agents\Continuation\StopReason;
use Cognesy\Agents\Continuation\StopSignal;
use Cognesy\Agents\Data\AgentState;
use Cognesy\Agents\Data\AgentStep;
use Cognesy\Agents\Drivers\CanAcceptToolRuntime;
use Cognesy\Agents\Drivers\CanUseTools;
use Cognesy\Agents\Drivers\ToolCalling\ToolCallingDriver;
use Cognesy\Agents\Enums\ExecutionStatus;
use Cognesy\Agents\Events\AgentExecutionAbandoned;
use Cognesy\Agents\Events\AgentExecutionCompleted;
use Cognesy\Agents\Events\AgentExecutionFailed;
use Cognesy\Agents\Events\AgentExecutionStarted;
use Cognesy\Agents\Events\AgentExecutionStopped;
use Cognesy\Agents\Events\AgentStepCompleted;
use Cognesy\Agents\Events\AgentStepStarted;
use Cognesy\Agents\Events\ContinuationEvaluated;
use Cognesy\Agents\Events\StopSignalReceived;
use Cognesy\Agents\Events\TokenUsageReported;
use Cognesy\Agents\Events\ToolCallBlocked;
use Cognesy\Agents\Exceptions\AgentException;
use Cognesy\Agents\Exceptions\ToolExecutionBlockedException;
use Cognesy\Agents\Hook\Data\HookContext;
use Cognesy\Agents\Interception\CanAcceptLifecycleInterceptor;
use Cognesy\Agents\Interception\CanInterceptAgentLifecycle;
use Cognesy\Agents\Interception\PassThroughInterceptor;
use Cognesy\Agents\Profile\AgentDescription;
use Cognesy\Agents\Profile\AgentProfile;
use Cognesy\Agents\Profile\AgentProfileBinder;
use Cognesy\Agents\Telemetry\AgentStateTelemetry;
use Cognesy\Agents\Telemetry\AgentTelemetry;
use Cognesy\Agents\Tool\Contracts\CanExecuteToolCalls;
use Cognesy\Agents\Tool\Contracts\ToolInterface;
use Cognesy\Agents\Tool\ToolExecutor;
use Cognesy\Events\Contracts\CanAcceptEventHandler;
use Cognesy\Events\Contracts\CanHandleEvents;
use Cognesy\Events\Support\ListenerGate;
use Cognesy\Logging\EventLog;
use Cognesy\Messages\ToolCall;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\InferenceRuntime;
use Cognesy\Polyglot\Inference\LLMProvider;
use DateTimeImmutable;
use Override;
use Throwable;

/**
 * Orchestrates the iterative use of tools based on a given state and stop signals.
 *
 * This class manages the process of using tools in a sequence of steps, allowing for
 * dynamic decision-making on whether to continue or stop based on stop signals
 * and continuation requests emitted by hooks.
 *
 * @phpstan-consistent-constructor
 *
 * `with()` relies on `new static()`. Subclasses must preserve this constructor's
 * named parameters and may only add optional trailing state.
 */
readonly class AgentLoop implements CanControlAgentLoop, CanAcceptEventHandler
{
    public function __construct(
        private Tools $tools,
        private CanExecuteToolCalls $toolExecutor,
        private CanUseTools $driver,
        private CanHandleEvents $events,
        private CanInterceptAgentLifecycle $interceptor,
        private AgentProfile $profile = new AgentProfile(
            identity: new Profile\AgentIdentity('anonymous', ''),
            tools: new Profile\ToolProfileList(),
            capabilities: new Profile\CapabilityProfileList(),
            hooks: new Profile\HookProfileList(),
        ),
    ) {}

    public static function default(): self {
        $events = EventLog::root('agent-loop');
        $interceptor = new PassThroughInterceptor();
        $tools = new Tools();
        $llm = LLMProvider::new();
        return new self(
            tools: $tools,
            toolExecutor: new ToolExecutor(
                tools: $tools,
                events: $events,
                interceptor: $interceptor,
            ),
            driver: new ToolCallingDriver(
                inference: InferenceRuntime::fromProvider($llm, events: $events),
                llm: $llm,
                messageCompiler: new ConversationWithCurrentToolTrace(),
                events: $events,
            ),
            events: $events,
            interceptor: $interceptor,
        );
    }

    // PUBLIC API //////////////////////////////////

    #[Override]
    public function execute(AgentState $state): AgentState {
        $finalState = $state;
        foreach ($this->iterate($state) as $stepState) {
            $finalState = $stepState;
        }
        return $finalState;
    }

    #[Override]
    public function iterate(AgentState $state): iterable {
        $driver = $this->bindToolRuntime($this->driver);
        $driver = $this->bindInterceptor($driver);
        $state = $this->onBeforeExecution($state);
        // Settled once, by whichever path gets there first: normal completion below,
        // or the outer finally when the caller abandons or throws into this generator.
        // Nothing it calls may yield - that is fatal in a force-closed generator.
        $settled = false;
        try {
            if ($this->shouldStopAtCheckpoint($state)) {
                $state = $this->onStop($state);
                $settled = true;
                $finalState = $this->onAfterExecution($state);
                if ($finalState->updatedAt() !== $state->updatedAt()) {
                    yield $finalState;
                }
                return;
            }

            while (true) {
                $stepStarted = false;
                try {
                    $state = $this->onBeforeStep($state);
                    if ($this->shouldStopAtCheckpoint($state)) {
                        $state = $this->onStop($state);
                        break;
                    }

                    $state = $state->withCurrentStepStarted();
                    $stepStarted = true;
                    $state = $this->handleToolUse($state, $driver);
                } catch (AgentStopException $stop) {
                    $state = $this->handleStopException($state, $stop);
                } catch (Throwable $error) {
                    $state = match (true) {
                        $stepStarted && !$state->hasCurrentStep() => $state->withCurrentStep(AgentStep::empty()),
                        default => $state,
                    };
                    $state = $this->onError($state, $error);
                } finally {
                    if ($stepStarted) {
                        $state = $this->onAfterStep($state);
                    }
                }
                if ($this->shouldStop($state)) {
                    $state = $this->onStop($state);
                    $state = $state->withCurrentStepCompleted();
                    break;
                }
                $state = $state->withCurrentStepCompleted();
                yield $state;
            }
            $finalState = match (true) {
                $state->hasCurrentStep() => $state->withCurrentStepCompleted(),
                default => $state,
            };
            $settled = true;
            $finalState = $this->onAfterExecution($finalState);
            if ($finalState->updatedAt() !== $state->updatedAt()) {
                yield $finalState;
            }
        } finally {
            if (!$settled) {
                $this->onAbandoned($state);
            }
        }
    }

    // LIFECYCLE HOOKS ////////////////////////////////////

    protected function onBeforeExecution(AgentState $state): AgentState {
        $state = $this->ensureNextExecution($state);
        $state = $state->with(executionCount: $state->executionCount() + 1);
        $state = $state->withExecutionStatus(ExecutionStatus::InProgress);
        $this->emitExecutionStarted($state, count($this->tools->names()));
        $state = $this->interceptor->intercept(HookContext::beforeExecution($state))->state();
        return $state;
    }

    protected function onBeforeStep(AgentState $state): AgentState {
        $this->emitStepStarted($state);
        $state = $this->interceptor->intercept(HookContext::beforeStep($state))->state();
        return $state;
    }

    protected function onAfterStep(AgentState $state): AgentState {
        $state = $this->interceptor->intercept(HookContext::afterStep($state))->state();
        $this->emitStepCompleted($state);
        return $state;
    }

    private function onStop(AgentState $state): AgentState {
        $state = $this->interceptor->intercept(HookContext::onStop($state))->state();
        if ($state->withExecutionCompleted()->status() === ExecutionStatus::Stopped) {
            $this->emitExecutionStopped($state);
        }
        return $state;
    }

    protected function onAfterExecution(AgentState $state): AgentState {
        $state = $this->interceptor->intercept(HookContext::afterExecution($state))->state();
        $state = $state->withExecutionCompleted();
        $this->emitExecutionFinished($state);
        return $state;
    }

    /**
     * Terminal teardown for an execution that never reached onAfterExecution(),
     * because the caller abandoned the generator or threw into it. Runs from the
     * loop's outer finally: it must not yield, and it must not escape, since an
     * exception raised while a generator is force-closed surfaces at whatever
     * statement happened to drop the last reference.
     */
    protected function onAbandoned(AgentState $state): void {
        $teardownError = '';
        try {
            $this->interceptor->intercept(HookContext::onAbandoned($state));
        } catch (Throwable $error) {
            $teardownError = $error->getMessage();
        }
        $this->emitExecutionAbandoned($state, $teardownError);
    }

    protected function onError(AgentState $state, Throwable $error): AgentState {
        $state = $state->withFailure(AgentException::fromError($error));
        $state = $this->interceptor->intercept(HookContext::onError($state, $state->errors()))->state();
        $this->emitExecutionFailed($state, $error);
        return $state;
    }

    // INTERNAL ///////////////////////////////////////////

    private function handleToolUse(AgentState $state, CanUseTools $driver): AgentState {
        try {
            $state = $this->useTools($state, $driver);
        } catch (ToolExecutionBlockedException $block) {
            $state = $this->handleToolBlockException($state, $block);
        }
        return $state;
    }

    private function handleToolBlockException(AgentState $state, ToolExecutionBlockedException $stop): AgentState {
        $this->emitToolCallBlocked($state, $stop->toolCall, $stop->getMessage(), $stop->hookName);
        return $this->onError($state, $stop);
    }

    private function handleStopException(AgentState $state, AgentStopException $stop): AgentState {
        $signal = StopSignal::fromStopException($stop);
        $this->emitStopSignalReceived($signal);
        return $state->withStopSignal($signal);
    }

    private function ensureNextExecution(AgentState $state): AgentState {
        return match ($state->status()) {
            ExecutionStatus::Completed, ExecutionStatus::Stopped, ExecutionStatus::Failed => $state->forNextExecution(),
            default => $state,
        };
    }

    protected function shouldStop(AgentState $state): bool {
        $shouldStop = match (true) {
            $state->shouldStop() => true,
            default => false,
        };
        $this->emitContinuationEvaluated($state);
        return $shouldStop;
    }

    private function shouldStopAtCheckpoint(AgentState $state): bool {
        $shouldStop = $state->executionContinuation()->shouldStop();
        if ($shouldStop) {
            $this->emitContinuationEvaluated($state);
        }

        return $shouldStop;
    }

    private function useTools(AgentState $state, CanUseTools $driver): AgentState {
        $state = $driver->useTools(state: $state);
        return $state;
    }

    private function bindToolRuntime(CanUseTools $driver): CanUseTools {
        return match (true) {
            $driver instanceof CanAcceptToolRuntime => $driver->withToolRuntime(
                tools: $this->tools,
                executor: $this->toolExecutor,
            ),
            default => $driver,
        };
    }

    private function bindInterceptor(CanUseTools $driver): CanUseTools {
        return match (true) {
            $driver instanceof CanAcceptLifecycleInterceptor => $driver->withInterceptor($this->interceptor),
            default => $driver,
        };
    }

    // EVENT DELEGATION ///////////////////////////////////

    /** @param callable(object): void $listener */
    public function wiretap(callable $listener): static {
        $this->events->wiretap($listener);
        return $this;
    }

    /** @param callable(object): void $listener */
    public function onEvent(string $eventClass, callable $listener): static {
        $this->events->addListener($eventClass, $listener);
        return $this;
    }

    // ACCESSORS ////////////////////////////////////////////

    public function tools(): Tools {
        return $this->tools;
    }

    public function toolExecutor(): CanExecuteToolCalls {
        return $this->toolExecutor;
    }

    public function driver(): CanUseTools {
        return $this->driver;
    }

    public function eventHandler(): CanHandleEvents {
        return $this->events;
    }

    public function interceptor(): ?CanInterceptAgentLifecycle {
        return $this->interceptor;
    }

    public function profile(): AgentProfile {
        return $this->profile;
    }

    public function describe(): AgentDescription {
        return new AgentDescription($this->profile);
    }

    // MUTATORS /////////////////////////////////////////////

    public function with(
        ?Tools $tools = null,
        ?CanExecuteToolCalls $toolExecutor = null,
        ?CanUseTools $driver = null,
        ?CanHandleEvents $events = null,
        ?CanInterceptAgentLifecycle $interceptor = null,
    ): static {
        $resolvedTools = $tools ?? $this->tools;
        $resolvedEvents = $events ?? $this->events;
        $resolvedInterceptor = $interceptor ?? $this->interceptor;
        $resolvedDriver = $driver ?? $this->driver;
        $resolvedProfile = $this->profile->withRuntime(
            tools: $resolvedTools,
            driver: $resolvedDriver,
            interceptor: $resolvedInterceptor,
        );
        $resolvedTools = AgentProfileBinder::tools($resolvedTools, $resolvedProfile);
        $resolvedDriver = AgentProfileBinder::driver($resolvedDriver, $resolvedProfile);
        $resolvedInterceptor = AgentProfileBinder::interceptor($resolvedInterceptor, $resolvedProfile);

        $resolvedExecutor = match (true) {
            $toolExecutor !== null => $toolExecutor,
            $tools !== null || $driver !== null || $events !== null || $interceptor !== null
                => new ToolExecutor($resolvedTools, $resolvedEvents, $resolvedInterceptor),
            default => $this->toolExecutor,
        };

        return new static(
            tools: $resolvedTools,
            toolExecutor: $resolvedExecutor,
            driver: $resolvedDriver,
            events: $resolvedEvents,
            interceptor: $resolvedInterceptor,
            profile: $resolvedProfile,
        );
    }

    public function withTools(Tools $tools): self {
        return $this->with(tools: $tools);
    }

    public function withTool(ToolInterface $tool): self {
        return $this->withTools($this->tools->withTool($tool));
    }

    public function withToolExecutor(CanExecuteToolCalls $executor): self {
        return $this->with(toolExecutor: $executor);
    }

    public function withDriver(CanUseTools $driver): self {
        return $this->with(driver: $driver);
    }

    public function withInterceptor(CanInterceptAgentLifecycle $interceptor): self {
        return $this->with(interceptor: $interceptor);
    }

    #[Override]
    public function withEventHandler(CanHandleEvents $events): static {
        return $this->with(events: $events);
    }

    // EVENT EMISSION ////////////////////////////////////////

    // The two "started" events carry the whole conversation. Listeners can join a built loop at any
    // time (onEvent(), wiretap()), so each emission asks whether anyone wants the event.

    private function emitExecutionStarted(AgentState $state, int $availableTools): void {
        if (!ListenerGate::wants($this->events, AgentExecutionStarted::class)) {
            return;
        }

        $event = new AgentExecutionStarted(
            agentId: $state->agentId()->toString(),
            executionId: $state->execution()?->executionId()->toString() ?? '',
            parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
            messageCount: $state->messages()->count(),
            availableTools: $availableTools,
            messages: $state->messages()->toArray(),
        );

        $this->events->dispatch(AgentTelemetry::attach($event, AgentStateTelemetry::loadSeed($state)));
    }

    private function emitStepStarted(AgentState $state): void {
        if (!ListenerGate::wants($this->events, AgentStepStarted::class)) {
            return;
        }

        $event = new AgentStepStarted(
            agentId: $state->agentId()->toString(),
            executionId: $state->execution()?->executionId()->toString() ?? '',
            parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
            stepNumber: $state->stepCount() + 1,
            messageCount: $state->messages()->count(),
            availableTools: $this->tools->count(),
            messages: $state->messages()->toArray(),
        );

        $this->events->dispatch(AgentTelemetry::attach($event, AgentStateTelemetry::loadSeed($state)));
    }

    private function emitStepCompleted(AgentState $state): void {
        $usage = $state->currentStep()?->usage() ?? new InferenceUsage(0, 0);
        $durationMs = ($state->currentStepDuration() ?? 0.0) * 1000;

        $event = new AgentStepCompleted(
            agentId: $state->agentId()->toString(),
            executionId: $state->execution()?->executionId()->toString() ?? '',
            parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
            stepNumber: $state->stepCount(),
            hasToolCalls: $state->currentStep()?->hasToolCalls() ?? false,
            errorCount: $state->currentStep()?->errors()?->count() ?? 0,
            errorMessages: $state->currentStep()?->errorsAsString() ?? '',
            usage: $usage,
            finishReason: $state->currentStep()?->finishReason(),
            startedAt: new DateTimeImmutable(),
            durationMs: $durationMs,
            outputMessages: $state->currentStep()?->outputMessages()->toArray() ?? [],
        );

        $this->events->dispatch(AgentTelemetry::attach($event, AgentStateTelemetry::loadSeed($state)));

        if ($usage->total() > 0) {
            $usageEvent = new TokenUsageReported(
                agentId: $state->agentId()->toString(),
                executionId: $state->execution()?->executionId()->toString() ?? '',
                parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
                operation: 'step',
                usage: $usage,
                context: [
                    'step' => $state->stepCount(),
                    'hasToolCalls' => $state->currentStep()?->hasToolCalls() ?? false,
                ],
            );

            $this->events->dispatch(AgentTelemetry::attach($usageEvent, AgentStateTelemetry::loadSeed($state)));
        }
    }

    private function emitExecutionStopped(AgentState $state): void {
        $signal = $state->stopSignal();
        $event = new AgentExecutionStopped(
            agentId: $state->agentId()->toString(),
            executionId: $state->execution()?->executionId()->toString() ?? '',
            parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
            stopReason: $signal?->reason ?? StopReason::Completed,
            stopMessage: $signal?->message ?? '',
            source: $signal?->source,
            totalSteps: $state->stepCount(),
            stopContext: $signal?->context ?? [],
        );

        $this->events->dispatch(AgentTelemetry::attach($event, AgentStateTelemetry::loadSeed($state)));
    }

    private function emitExecutionAbandoned(AgentState $state, string $teardownError): void {
        $event = new AgentExecutionAbandoned(
            agentId: $state->agentId()->toString(),
            executionId: $state->execution()?->executionId()->toString() ?? '',
            parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
            status: $state->status(),
            totalSteps: $state->stepCount(),
            teardownError: $teardownError,
        );

        $this->events->dispatch(AgentTelemetry::attach($event, AgentStateTelemetry::loadSeed($state)));
    }

    private function emitExecutionFinished(AgentState $state): void {
        $assistantMessages = $state->messages()->forRoles(['assistant']);
        $event = new AgentExecutionCompleted(
            agentId: $state->agentId()->toString(),
            executionId: $state->execution()?->executionId()->toString() ?? '',
            parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
            status: $state->status() ?? ExecutionStatus::Completed,
            totalSteps: $state->stepCount(),
            totalUsage: $state->usage(),
            errors: $state->currentStep()?->errorsAsString(),
            outputMessages: $assistantMessages->isEmpty() ? [] : [$assistantMessages->last()->toArray()],
        );

        $this->events->dispatch(AgentTelemetry::attach($event, AgentStateTelemetry::loadSeed($state)));
    }

    private function emitExecutionFailed(AgentState $state, Throwable $exception): void {
        $event = new AgentExecutionFailed(
            agentId: $state->agentId()->toString(),
            executionId: $state->execution()?->executionId()->toString() ?? '',
            parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
            exception: $exception,
            status: $state->status() ?? ExecutionStatus::Failed,
            stepsCompleted: $state->stepCount(),
            totalUsage: $state->usage(),
            errors: $state->currentStep()?->errorsAsString(),
        );

        $this->events->dispatch(AgentTelemetry::attach($event, AgentStateTelemetry::loadSeed($state)));
    }

    private function emitContinuationEvaluated(AgentState $state): void {
        $this->events->dispatch(new ContinuationEvaluated(
            agentId: $state->agentId()->toString(),
            executionId: $state->execution()?->executionId()->toString() ?? '',
            parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
            stepNumber: $state->stepCount(),
            executionState: $state->execution(),
        ));
    }

    private function emitToolCallBlocked(AgentState $state, ToolCall $toolCall, string $reason, ?string $hookName): void {
        $event = new ToolCallBlocked(
            agentId: $state->agentId()->toString(),
            executionId: $state->execution()?->executionId()->toString() ?? '',
            parentAgentId: $state->parentAgentId() !== null ? (string) $state->parentAgentId() : null,
            stepNumber: $state->stepCount() + 1,
            tool: $toolCall->name(),
            args: $toolCall->args(),
            reason: $reason,
            hookName: $hookName,
        );

        $this->events->dispatch(AgentTelemetry::attach($event, AgentStateTelemetry::loadSeed($state)));
    }

    private function emitStopSignalReceived(StopSignal $signal): void {
        $this->events->dispatch(new StopSignalReceived(
            reason: $signal->reason,
            message: $signal->message,
            context: $signal->context,
            source: $signal->source,
        ));
    }
}
