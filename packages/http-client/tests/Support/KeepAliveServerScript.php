<?php declare(strict_types=1);

// Single-process HTTP/1.1 server that keeps connections open, which PHP's built-in server
// does not. Prints its port, then answers every request with the number of the connection
// that carried it, so a test can see whether connections are reused.

$listener = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
echo substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1), "\n";

$connections = [];
$buffers = [];
$accepted = 0;

while (true) {
    $readable = [$listener, ...$connections];
    $write = null;
    $except = null;
    stream_select($readable, $write, $except, null);

    foreach ($readable as $socket) {
        if ($socket === $listener) {
            $connections[++$accepted] = stream_socket_accept($listener);
            $buffers[$accepted] = '';
            continue;
        }

        $number = array_search($socket, $connections, true);
        $data = fread($socket, 8192);
        if ($data === '' || $data === false) {
            fclose($socket);
            unset($connections[$number], $buffers[$number]);
            continue;
        }

        $buffers[$number] .= $data;
        if (!str_contains($buffers[$number], "\r\n\r\n")) {
            continue;
        }

        $buffers[$number] = '';
        $body = (string) $number;
        fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
    }
}
