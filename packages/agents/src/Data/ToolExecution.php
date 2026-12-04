<?php declare(strict_types=1);

namespace Cognesy\Agents\Data;

use Cognesy\Agents\Exceptions\ToolCallBlockedException;
use Cognesy\Agents\Exceptions\ToolExecutionException;
use Cognesy\Messages\ToolCall;
use Cognesy\Utils\Result\Failure;
use Cognesy\Utils\Result\Result;
use Cognesy\Utils\Result\Success;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final readonly class ToolExecution
{
    private ToolExecutionId $id;
    private DateTimeImmutable $startedAt;
    private DateTimeImmutable $completedAt;
    private ToolCall $toolCall;
    private Result $result;

    public function __construct(
        ToolCall $toolCall,
        Result $result,
        DateTimeImmutable $startedAt,
        DateTimeImmutable $completedAt,
        ?ToolExecutionId $id = null,
    ) {
        $this->toolCall = $toolCall;
        $this->result = $result;
        $this->startedAt = $startedAt;
        $this->completedAt = $completedAt;
        $this->id = $id ?? ToolExecutionId::generate();
    }

    // CONSTRUCTORS ////////////////////////////////////////////

    public static function blocked(ToolCall $toolCall, string $message): ToolExecution {
        $now = new DateTimeImmutable();
        return new ToolExecution(
            toolCall: $toolCall,
            result: Failure::from(new ToolExecutionException(
                message: $message,
                toolCall: $toolCall,
            )),
            startedAt: $now,
            completedAt: $now,
        );
    }

    // ACCESSORS ///////////////////////////////////////////////
    public function toolCall(): ToolCall {
        return $this->toolCall;
    }

    public function id(): ToolExecutionId {
        return $this->id;
    }

    public function startedAt(): DateTimeImmutable {
        return $this->startedAt;
    }

    public function completedAt(): DateTimeImmutable {
        return $this->completedAt;
    }

    public function name(): string {
        return $this->toolCall->name();
    }

    public function args(): array {
        return $this->toolCall->args();
    }

    public function result(): Result {
        return $this->result;
    }

    public function value(): mixed {
        return match (true) {
            $this->result instanceof Success => $this->result->unwrap(),
            default => null,
        };
    }

    public function error(): ?Throwable {
        return match (true) {
            $this->result instanceof Failure => $this->result->exception(),
            default => null,
        };
    }

    public function errorMessage(): string {
        return match (true) {
            $this->result instanceof Failure => $this->result->errorMessage(),
            default => '',
        };
    }

    public function hasError(): bool {
        return $this->result->isFailure();
    }

    public function errorAsString(): ?string {
        return match (true) {
            $this->result instanceof Failure => $this->result->errorMessage(),
            default => null,
        };
    }

    public function wasBlocked(): bool {
        return $this->error() instanceof ToolCallBlockedException;
    }

    // SERIALIZATION /////////////////////////////////////////

    public function toArray(): array {
        $failure = $this->result->isFailure() ? $this->result : null;

        return [
            'id' => $this->id->value,
            'tool_call' => [
                'id' => (string) ($this->toolCall->id() ?? ''),
                'name' => $this->toolCall->name(),
                'arguments' => $this->toolCall->args(),
            ],
            'result' => $this->result->isSuccess() ? json_encode($this->value(), JSON_THROW_ON_ERROR) : null,
            'resultEncoding' => 'json',
            'error' => $failure?->exception()->getMessage(),
            'startedAt' => $this->startedAt->format('Y-m-d\TH:i:s.uP'),
            'completedAt' => $this->completedAt->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    public static function fromArray(array $data): ToolExecution {
        return new ToolExecution(
            toolCall: ToolCall::fromArray($data['tool_call'] ?? []),
            result: self::makeResult($data),
            startedAt: self::parseDate($data['startedAt'] ?? null),
            completedAt: self::parseDate($data['completedAt'] ?? $data['endedAt'] ?? null),
            id: isset($data['id']) ? new ToolExecutionId($data['id']) : null,
        );
    }

    // INTERNAL ////////////////////////////////////////////////

    private static function makeResult(array $data): Result {
        return match (true) {
            self::hasNonEmptyErrorKey($data) => self::makeFailure(
                error: $data['error'],
                toolCall: ToolCall::fromArray($data['tool_call'] ?? []),
            ),
            array_key_exists('result', $data) => Result::from(self::resultValue($data)),
            default => Result::success(null),
        };
    }

    private static function resultValue(array $data): mixed {
        return match ($data['resultEncoding'] ?? null) {
            null => $data['result'],
            'json' => self::decodeResult($data['result']),
            default => throw new InvalidArgumentException('Unsupported tool result encoding'),
        };
    }

    private static function decodeResult(mixed $value): mixed {
        if (!is_string($value)) {
            throw new InvalidArgumentException('JSON tool result must be a string');
        }
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function hasNonEmptyErrorKey(array $data): bool {
        return array_key_exists('error', $data)
            && $data['error'] !== null
            && $data['error'] !== '';
    }

    private static function makeFailure(mixed $error, ToolCall $toolCall): Failure {
        return match (true) {
            $error instanceof Failure => $error,
            $error instanceof Throwable => Result::failure($error),
            is_string($error) => Result::failure(new RuntimeException($error)),
            default => Result::failure(new ToolExecutionException('Unknown error', $toolCall)),
        };
    }

    private static function parseDate(mixed $value): DateTimeImmutable {
        return match (true) {
            $value instanceof DateTimeImmutable => $value,
            is_string($value) && $value !== '' => new DateTimeImmutable($value),
            default => new DateTimeImmutable(),
        };
    }
}
