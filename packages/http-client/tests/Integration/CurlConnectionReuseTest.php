<?php declare(strict_types=1);

namespace Cognesy\Http\Tests\Integration;

use Cognesy\Events\Dispatchers\EventDispatcher;
use Cognesy\Http\Config\HttpClientConfig;
use Cognesy\Http\Data\HttpRequest;
use Cognesy\Http\Drivers\Curl\CurlDriver;
use RuntimeException;

/** Returns the number of the server connection that carried the request. */
function connectionUsedBy(CurlDriver $driver, string $url, bool $streamed = false): int {
    $response = $driver->handle(new HttpRequest($url, 'GET', [], '', ['stream' => $streamed]));

    return (int) match ($streamed) {
        true => implode('', iterator_to_array($response->stream(), false)),
        false => $response->body(),
    };
}

beforeEach(function () {
    $this->server = proc_open(
        [PHP_BINARY, __DIR__ . '/../Support/KeepAliveServerScript.php'],
        [1 => ['pipe', 'w']],
        $pipes,
    ) ?: throw new RuntimeException('Failed to start the keep-alive test server');
    $this->url = 'http://127.0.0.1:' . trim((string) fgets($pipes[1])) . '/';
    $this->driver = new CurlDriver(new HttpClientConfig(driver: 'curl'), new EventDispatcher());
});

afterEach(function () {
    proc_terminate($this->server);
    proc_close($this->server);
});

it('reuses one connection for consecutive sync and streamed requests', function () {
    expect(connectionUsedBy($this->driver, $this->url))->toBe(1)
        ->and(connectionUsedBy($this->driver, $this->url))->toBe(1)
        ->and(connectionUsedBy($this->driver, $this->url, streamed: true))->toBe(1)
        ->and(connectionUsedBy($this->driver, $this->url, streamed: true))->toBe(1);
});

it('does not share connections between drivers', function () {
    $other = new CurlDriver(new HttpClientConfig(driver: 'curl'), new EventDispatcher());

    expect(connectionUsedBy($this->driver, $this->url))->toBe(1)
        ->and(connectionUsedBy($other, $this->url))->toBe(2);
});

it('does not send on a connection inherited from the parent process', function () {
    expect(connectionUsedBy($this->driver, $this->url))->toBe(1);

    $result = tempnam(sys_get_temp_dir(), 'curl-reuse-');
    $child = pcntl_fork();
    if ($child === 0) {
        file_put_contents($result, (string) connectionUsedBy($this->driver, $this->url));
        // Ends the child without running the test runner's shutdown handlers.
        posix_kill(posix_getpid(), SIGKILL);
    }
    pcntl_waitpid($child, $status);
    $childConnection = (int) file_get_contents($result);
    unlink($result);

    expect($childConnection)->toBe(2)
        ->and(connectionUsedBy($this->driver, $this->url))->toBe(1);
})->skip(!function_exists('pcntl_fork') || !function_exists('posix_kill'), 'needs pcntl and posix');
