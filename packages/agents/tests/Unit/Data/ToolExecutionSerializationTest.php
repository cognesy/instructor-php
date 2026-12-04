<?php declare(strict_types=1);

use Cognesy\Agents\Data\ToolExecution;
use Cognesy\Messages\ToolCall;
use Cognesy\Utils\Result\Result;

it('round trips serialized tool result values without changing their type', function (mixed $value) {
    $execution = new ToolExecution(
        toolCall: new ToolCall('write', [], 'call-1'),
        result: Result::success($value),
        startedAt: new DateTimeImmutable('2026-01-01T00:00:00Z'),
        completedAt: new DateTimeImmutable('2026-01-01T00:00:01Z'),
    );
    $wire = json_decode(json_encode($execution->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    $restored = ToolExecution::fromArray($wire);

    expect($restored->value())->toBe($value)
        ->and($restored->toArray())->toBe($execution->toArray());
})->with([
    'text' => ['saved result'],
    'json-looking text' => ['{"number":42}'],
    'integer' => [42],
    'false' => [false],
    'null' => [null],
    'array' => [['id' => 'saved-1', 'count' => 2]],
]);

it('keeps unmarked raw hydration values unchanged', function () {
    $execution = ToolExecution::fromArray(['tool_call' => ['name' => 'write'], 'result' => '42']);
    expect($execution->value())->toBe('42');
});

it('preserves the message of a serialized failure', function () {
    $execution = ToolExecution::blocked(new ToolCall('write', [], 'call-1'), 'outcome unknown');
    expect(ToolExecution::fromArray($execution->toArray())->errorMessage())->toBe($execution->errorMessage());
});

it('rejects malformed explicitly encoded results', function () {
    ToolExecution::fromArray(['resultEncoding' => 'json', 'result' => '{broken']);
})->throws(JsonException::class);

it('rejects unknown result encodings', function () {
    ToolExecution::fromArray(['resultEncoding' => 'future', 'result' => '42']);
})->throws(InvalidArgumentException::class);
