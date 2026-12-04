<?php declare(strict_types=1);

use Cognesy\Http\Contracts\CanHandleHttpRequest;
use Cognesy\Http\Data\HttpRequest;
use Cognesy\Http\Data\HttpResponse;
use Cognesy\Http\Exceptions\NetworkException;
use Cognesy\Http\Extras\Middleware\RetryMiddleware;
use Cognesy\Http\Extras\Support\RetryPolicy;

it('allows sibling HTTP requests during backoff and propagates cancellation', function (bool $exception, bool $cancel) {
    $handler = new class($exception) implements CanHandleHttpRequest {
        public int $attempts = 0;

        public function __construct(private readonly bool $exception) {}

        public function handle(HttpRequest $request): HttpResponse {
            $this->attempts++;
            if ($this->attempts !== 1) {
                return HttpResponse::sync(200, [], 'ok');
            }
            $response = HttpResponse::sync(503, ['Retry-After' => '1'], 'retry');
            if ($this->exception) {
                throw new NetworkException('temporary failure', $request, $response);
            }
            return $response;
        }
    };
    $delays = [];
    $middleware = new RetryMiddleware(
        new RetryPolicy(baseDelayMs: 0, maxDelayMs: 50, jitter: 'none'),
        delay: function (int $milliseconds) use (&$delays): void {
            $delays[] = $milliseconds;
            Fiber::suspend('waiting');
        },
    );
    $request = new HttpRequest('https://example.test', 'GET', [], '', []);
    $retrying = new Fiber(fn() => $middleware->handle($request, $handler));
    expect($retrying->start())->toBe('waiting');
    $sibling = new Fiber(fn() => $middleware->handle($request, $handler));
    $sibling->start();
    expect($sibling->getReturn()->statusCode())->toBe(200)
        ->and($retrying->isSuspended())->toBeTrue()
        ->and($delays)->toBe([50]);

    if ($cancel) {
        $cancelled = new RuntimeException('cancelled by host');
        expect(fn() => $retrying->throw($cancelled))->toThrow($cancelled);
        expect($handler->attempts)->toBe(2)->and($retrying->isTerminated())->toBeTrue();
        return;
    }
    $retrying->resume();
    expect($retrying->getReturn()->statusCode())->toBe(200)
        ->and($handler->attempts)->toBe(3);
})->with([
    'response retry' => [false, false],
    'exception retry' => [true, false],
    'cancel response backoff' => [false, true],
    'cancel exception backoff' => [true, true],
]);
