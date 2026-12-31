<?php declare(strict_types=1);

namespace Cognesy\Agents\Data;

use Cognesy\Agents\Collections\ToolExecutions;
use Cognesy\Agents\Enums\AgentStepType;
use Cognesy\Messages\Messages;
use Cognesy\Messages\ToolCalls;
use Cognesy\Polyglot\Inference\Data\InferenceResponse;
use Cognesy\Polyglot\Inference\Data\InferenceUsage;
use Cognesy\Polyglot\Inference\Enums\InferenceFinishReason;
use Cognesy\Utils\Exceptions\ErrorList;
use Throwable;

/**
 * Immutable step snapshot from agent execution.
 *
 * Timing and stop signal are owned by StepExecution.
 */
final readonly class AgentStep
{
    private AgentStepId $id;
    private Messages $inputMessages;
    private InferenceResponse $inferenceResponse;
    private ToolExecutions $toolExecutions;
    private ToolCalls $requestedToolCalls;
    private ErrorList $errors;
    private Messages $outputMessages;
    private Messages $historyMessages;

    public function __construct(
        ?Messages $inputMessages = null,
        ?Messages $outputMessages = null,
        ?InferenceResponse $inferenceResponse = null,
        ?ToolExecutions $toolExecutions = null,
        ?ToolCalls $requestedToolCalls = null,
        ?ErrorList $errors = null,
        ?Messages $historyMessages = null,
        ?AgentStepId $id = null,
    ) {
        $this->id = $id ?? AgentStepId::generate();
        $this->inputMessages = $inputMessages ?? Messages::empty();
        $this->outputMessages = $outputMessages ?? Messages::empty();
        $this->toolExecutions = $toolExecutions ?? new ToolExecutions();
        $this->inferenceResponse = $inferenceResponse ?? new InferenceResponse();
        $this->requestedToolCalls = $requestedToolCalls ?? $this->inferenceResponse->message()->toolCalls();
        $this->historyMessages = $historyMessages ?? $this->outputMessages;

        $providedErrors = $errors ?? ErrorList::empty();
        $toolErrors = $this->toolExecutions->errors();
        $this->errors = $toolErrors->withAppendedExceptions(...$providedErrors->all());
    }

    public static function empty(): self {
        return new self();
    }

    public static function failure(
        Throwable $error,
        ?Messages $inputMessages = null,
    ): self {
        return new self(
            inputMessages: $inputMessages ?? Messages::empty(),
            outputMessages: Messages::empty(),
            errors: new ErrorList($error),
        );
    }

    public function withError(Throwable $error): self {
        $newErrors = $this->errors->withAppendedExceptions($error);
        return new self(
            inputMessages: $this->inputMessages,
            outputMessages: $this->outputMessages,
            inferenceResponse: $this->inferenceResponse,
            toolExecutions: $this->toolExecutions,
            requestedToolCalls: $this->requestedToolCalls,
            errors: $newErrors,
            historyMessages: $this->historyMessages,
            id: $this->id,
        );
    }

    public function hasErrors(): bool {
        return $this->errors->hasAny();
    }

    public function errors(): ErrorList {
        return $this->errors;
    }

    public function errorsAsString(): string {
        return $this->errors->toMessagesString();
    }

    public function id(): AgentStepId {
        return $this->id;
    }

    public function stepId(): AgentStepId {
        return $this->id();
    }

    public function stepType(): AgentStepType {
        return $this->deriveStepType();
    }

    // MESSAGES ////////////////////////////////////////////////////

    public function inputMessages(): Messages {
        return $this->inputMessages;
    }

    public function outputMessages(): Messages {
        return $this->outputMessages;
    }

    public function historyMessages(): Messages {
        return $this->historyMessages;
    }

    // INFERENCE RESPONSE //////////////////////////////////////////

    public function inferenceResponse(): InferenceResponse {
        return $this->inferenceResponse;
    }

    public function usage(): InferenceUsage {
        return $this->inferenceResponse->usage();
    }

    public function finishReason(): ?InferenceFinishReason {
        return $this->inferenceResponse->finishReason();
    }

    // TOOL CALLS //////////////////////////////////////////////////

    /**
     * Tool calls requested by the model in this step.
     */
    public function requestedToolCalls(): ToolCalls {
        return $this->requestedToolCalls;
    }

    /**
     * Tool calls that were actually executed in this step.
     */
    public function executedToolCalls(): ToolCalls {
        return $this->toolExecutions->toolCalls();
    }

    /**
     * Legacy alias for requested tool calls.
     */
    public function toolCalls(): ToolCalls {
        return $this->requestedToolCalls();
    }

    public function hasToolCalls(): bool {
        return $this->requestedToolCalls()->hasAny();
    }

    // TOOL EXECUTIONS /////////////////////////////////////////////

    public function toolExecutions(): ToolExecutions {
        return $this->toolExecutions;
    }

    public function errorExecutions(): ToolExecutions {
        return new ToolExecutions(...$this->toolExecutions->havingErrors());
    }

    // SERIALIZATION ///////////////////////////////////////////////

    /** With a table, the step's messages are written as positions in it instead of in full. */
    public function toArray(?StepMessageTable $table = null): array {
        return [
            'id' => $this->id->value,
            ...$this->messagesToArray($table),
            'requestedToolCalls' => $this->requestedToolCalls->toArray(),
            'toolExecutions' => $this->toolExecutions->toArray(),
            'errors' => array_map(
                static fn (Throwable $error): array => [
                    'message' => $error->getMessage(),
                    'class' => get_class($error),
                ],
                $this->errors->all(),
            ),
            'inferenceResponse' => $this->inferenceResponse->toArray(),
        ];
    }

    public static function fromArray(array $data, ?StepMessageTable $table = null): self {
        $inferenceResponse = self::hydrateInferenceResponse($data);
        return new self(
            inputMessages: self::hydrateMessages($data, 'inputMessages', $table),
            outputMessages: self::hydrateMessages($data, 'outputMessages', $table),
            inferenceResponse: $inferenceResponse,
            toolExecutions: isset($data['toolExecutions'])
                ? ToolExecutions::fromArray($data['toolExecutions'])
                : null,
            requestedToolCalls: isset($data['requestedToolCalls'])
                ? ToolCalls::fromArray($data['requestedToolCalls'])
                : null,
            errors: ErrorList::fromArray($data['errors'] ?? []),
            historyMessages: self::hydrateMessages($data, 'historyMessages', $table),
            id: isset($data['id']) ? new AgentStepId($data['id']) : null,
        );
    }

    public function toString(): string {
        $toolCalls = $this->requestedToolCalls();
        return ($this->outputMessages()->toString() ?: '(no response)')
            . ' ['
            . ($toolCalls->hasAny() ? $toolCalls->toString() : '(-)')
            . ']';
    }

    // INTERNAL ////////////////////////////////////////////////////

    private function deriveStepType(): AgentStepType {
        if ($this->errors->hasAny()) {
            return AgentStepType::Error;
        }

        if ($this->toolExecutions->hasErrors()) {
            return AgentStepType::Error;
        }

        if ($this->requestedToolCalls()->hasAny()) {
            return AgentStepType::ToolExecution;
        }

        return AgentStepType::FinalResponse;
    }

    private function messagesToArray(?StepMessageTable $table): array {
        if ($table === null) {
            return [
                'inputMessages' => $this->inputMessages->toArray(),
                'outputMessages' => $this->outputMessages->toArray(),
                'historyMessages' => $this->historyMessages->toArray(),
            ];
        }

        return ['messagePositions' => [
            'inputMessages' => $table->positionsOf($this->inputMessages),
            'outputMessages' => $table->positionsOf($this->outputMessages),
            'historyMessages' => $table->positionsOf($this->historyMessages),
        ]];
    }

    private static function hydrateMessages(array $data, string $key, ?StepMessageTable $table): ?Messages {
        return match (true) {
            isset($data['messagePositions'][$key]) => ($table ?? StepMessageTable::fromArray([]))
                ->messagesAt($data['messagePositions'][$key]),
            isset($data[$key]) => Messages::fromArray($data[$key]),
            default => null,
        };
    }

    private static function hydrateInferenceResponse(array $data): InferenceResponse {
        $response = isset($data['inferenceResponse'])
            ? InferenceResponse::fromArray($data['inferenceResponse'])
            : new InferenceResponse();

        return $response;
    }
}
