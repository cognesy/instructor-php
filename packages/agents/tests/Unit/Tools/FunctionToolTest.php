<?php declare(strict_types=1);

use Cognesy\Agents\Tool\Tools\FunctionTool;

it('reflects and invokes typed required parameters', function () {
    $tool = FunctionTool::fromCallable(static fn(string $title, string $body): string => "$title:$body");
    $schema = $tool->toToolSchema()->parameters();

    expect($schema['required'])->toBe(['title', 'body'])
        ->and($schema['properties']['title']['type'])->toBe('string')
        ->and($tool(title: 'note', body: 'text'))->toBe('note:text')
        ->and(($tool->function())('note', 'text'))->toBe('note:text');
});

it('preserves optional callback defaults', function () {
    $tool = FunctionTool::fromCallable(static fn(string $title = 'default'): string => $title);
    $schema = $tool->toToolSchema()->parameters();

    expect($schema['required'] ?? [])->toBe([])
        ->and($tool())->toBe('default')
        ->and($tool('explicit'))->toBe('explicit');
});

it('reflects and invokes typed variadic parameters', function () {
    $tool = FunctionTool::fromCallable(static fn(string ...$titles): string => implode(',', $titles));
    $schema = $tool->toToolSchema()->parameters();

    expect($schema['properties']['titles']['type'])->toBe('array')
        ->and($schema['properties']['titles']['items']['type'])->toBe('string')
        ->and($schema['required'] ?? [])->toBe([])
        ->and($tool())->toBe('')
        ->and($tool('one', 'two'))->toBe('one,two');
});

it('converts callable objects to callable closures', function () {
    $callback = new class {
        public function __invoke(string $value): string { return strtoupper($value); }
    };
    $tool = FunctionTool::fromCallable($callback);

    expect($tool('value'))->toBe('VALUE')
        ->and($tool->function())->toBeInstanceOf(Closure::class);
});
