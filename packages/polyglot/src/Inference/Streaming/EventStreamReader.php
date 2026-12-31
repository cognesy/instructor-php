<?php declare(strict_types=1);

namespace Cognesy\Polyglot\Inference\Streaming;

use Closure;
use Cognesy\Events\Support\ListenerGate;
use Cognesy\Polyglot\Inference\Events\StreamEventParsed;
use Cognesy\Polyglot\Inference\Events\StreamEventReceived;
use Generator;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Handles reading and processing event streams.
 *
 * The EventStreamReader is responsible for reading data from a stream,
 * processing each line of input, and dispatching events for raw and
 * parsed data. It provides a mechanism for custom parsing of stream
 * data and integrates with an event dispatching system.
 */
class EventStreamReader
{
    protected EventDispatcherInterface $events;
    /** @var (Closure(string): (string|bool))|null */
    protected ?Closure $parser;

    /**
     * Whether anything actually consumes the per-chunk stream events.
     *
     * Constructing a StreamEventReceived/StreamEventParsed costs ~0.9us each (the base
     * Event generates a UUID via random_bytes() plus a DateTimeImmutable), and the stream
     * path builds two of them per chunk. That cost was previously paid in full even with
     * zero listeners, because the events were constructed at the call site before being
     * handed to dispatch(). Resolved once per reader — a reader is built per request in
     * BaseInferenceRequestDriver, so listeners registered mid-stream are not picked up.
     */
    private readonly bool $emitReceived;
    private readonly bool $emitParsed;

    /**
     * @param Closure(string): (string|bool)|null $parser
     */
    public function __construct(
        EventDispatcherInterface $events,
        ?Closure $parser = null,
    ) {
        $this->events = $events;
        $this->parser = $parser;
        $this->emitReceived = ListenerGate::wants($events, StreamEventReceived::class);
        $this->emitParsed = ListenerGate::wants($events, StreamEventParsed::class);
    }

    /**
     * Processes data from an iterable stream, dispatches events for received and parsed data,
     * and yields processed data.
     *
     * @param iterable $stream The input stream iterable providing data to be processed.
     * @return Generator The generator yielding processed data after parsing.
     */
    public function eventsFrom(iterable $stream): Generator {
        if ($this->parser !== null) {
            yield from $this->eventsFromSse($stream);
            return;
        }

        foreach ($this->readLines($stream) as $line) {
            if ($this->emitReceived) {
                $this->events->dispatch(new StreamEventReceived($line));
            }
            $processedData = $this->processLine($line);
            if ($processedData === false) {
                break;
            }
            if (is_string($processedData)) {
                if ($this->emitParsed) {
                    $this->events->dispatch(new StreamEventParsed($processedData));
                }
                yield $processedData;
            }
        }
    }

    // INTERNAL //////////////////////////////////////////////

    /**
     * Parses stream as SSE events (blank-line delimited) and yields parser output.
     */
    protected function eventsFromSse(iterable $stream): Generator {
        $terminated = false;
        foreach ($this->readSseEvents($stream) as $event) {
            if ($terminated) {
                continue;
            }
            if ($this->emitReceived) {
                $this->events->dispatch(new StreamEventReceived($event));
            }
            $processedData = $this->processSseEvent($event);
            if ($processedData === false) {
                $terminated = true;
                continue;
            }
            if (is_string($processedData)) {
                if ($this->emitParsed) {
                    $this->events->dispatch(new StreamEventParsed($processedData));
                }
                yield $processedData;
            }
        }
    }

    /**
     * Reads and extracts complete lines from an iterable stream.
     *
     * @param iterable $stream The input stream iterable providing chunks of data.
     * @return Generator A generator yielding complete lines of data ending with a newline character.
     */
    protected function readLines(iterable $stream): Generator {
        $buffer = '';
        $lineStart = 0;

        foreach ($stream as $chunk) {
            // What is already buffered holds no newline, so only the new bytes are searched.
            $searchFrom = strlen($buffer);
            $buffer .= $chunk;
            $bufferLength = strlen($buffer);

            while (false !== ($pos = strpos($buffer, "\n", $searchFrom))) {
                yield substr($buffer, $lineStart, $pos - $lineStart + 1);
                $lineStart = $pos + 1;
                $searchFrom = $lineStart;
            }

            if ($lineStart === $bufferLength) {
                $buffer = '';
                $lineStart = 0;
                continue;
            }

            if ($lineStart > 0) {
                $buffer = substr($buffer, $lineStart);
                $lineStart = 0;
            }
        }

        if ($buffer !== '') {
            yield substr($buffer, $lineStart);
        }
    }

    /**
     * Reads blank-line delimited SSE events from stream.
     *
     * @param iterable $stream
     * @return Generator<string>
     */
    protected function readSseEvents(iterable $stream): Generator {
        $eventLines = [];
        // The implicit-boundary heuristic asks two questions of the lines buffered so far.
        // Answering them by scanning the buffer on every line is quadratic when the buffer
        // keeps growing -- a relay emitting `event:` lines with no data line and no blank
        // separators took ~117ms for 4000 lines. Both answers are maintained here in O(1)
        // instead.
        $hasDataLine = false;
        $allLinesStandaloneData = true;
        $anyStandaloneDataLine = false;

        foreach ($this->readLines($stream) as $line) {
            $line = rtrim($line, "\r\n");
            if ($line === '') {
                if ($eventLines === []) {
                    continue;
                }

                yield implode("\n", $eventLines);
                $eventLines = [];
                $hasDataLine = false;
                $allLinesStandaloneData = true;
                $anyStandaloneDataLine = false;
                continue;
            }

            $flush = $eventLines !== [] && $this->shouldFlushForLine(
                $line,
                hasDataLine: $hasDataLine,
                isStandaloneDataEvent: $allLinesStandaloneData && $anyStandaloneDataLine,
            );
            if ($flush) {
                yield implode("\n", $eventLines);
                $eventLines = [];
                $hasDataLine = false;
                $allLinesStandaloneData = true;
                $anyStandaloneDataLine = false;
            }

            $eventLines[] = $line;

            if (str_starts_with($line, 'data:')) {
                $hasDataLine = true;
                if ($this->isStandaloneDataLine($line)) {
                    $anyStandaloneDataLine = true;
                } else {
                    $allLinesStandaloneData = false;
                }
            } elseif (!str_starts_with($line, ':')) {
                // Comment lines are ignored by the standalone-data test; anything else
                // disqualifies the buffer from being a standalone-data event.
                $allLinesStandaloneData = false;
            }
        }

        if ($eventLines === []) {
            return;
        }

        yield implode("\n", $eventLines);
    }

    /**
     * Compatibility heuristic for relays that emit line-delimited SSE data without
     * blank-line separators. Works from facts about the buffered lines rather than the
     * lines themselves, so it costs the same regardless of buffer size.
     */
    private function shouldFlushForLine(
        string $line,
        bool $hasDataLine,
        bool $isStandaloneDataEvent,
    ): bool {
        if (str_starts_with($line, 'event:') && $hasDataLine) {
            return true;
        }

        if (!str_starts_with($line, 'data:')) {
            return false;
        }

        if (!$this->isStandaloneDataLine($line)) {
            return false;
        }

        return $isStandaloneDataEvent;
    }

    protected function isStandaloneDataLine(string $line): bool {
        if (!str_starts_with($line, 'data:')) {
            return false;
        }

        $line = rtrim($line);
        if ($line === 'data:') {
            return false;
        }

        return !in_array($line[-1], [',', ':', '{', '[', '\\'], true);
    }

    /**
     * Processes a single line of input, trims whitespace, attempts to parse it,
     * and optionally performs a debug dump if needed.
     *
     * @param string $line The input line to be processed.
     * @return string|bool|null Returns processed data string, false for explicit stream termination, or null to skip.
     */
    protected function processLine(string $line): string|bool|null {
        $line = trim($line);
        if ($line === '') {
            return null;
        }
        $data = $this->parse($line);
        if ($data === false) {
            return false;
        }
        if ($data === true || $data === '') {
            return null;
        }
        return $data;
    }

    /**
     * Processes one SSE event and returns parser output.
     */
    protected function processSseEvent(string $event): string|bool|null {
        // One "data: ..." line is what nearly every provider event looks like, and it is
        // already in the form the general path below would rebuild.
        $isPlainDataLine = str_starts_with($event, 'data: ')
            && !str_starts_with($event, 'data:  ')
            && !str_contains($event, "\n");
        if ($isPlainDataLine) {
            return $this->processLine($event);
        }

        $dataLines = [];
        foreach (explode("\n", $event) as $line) {
            if ($line === '' || str_starts_with($line, ':')) {
                continue;
            }

            if (!str_contains($line, ':')) {
                continue;
            }

            [$field, $value] = explode(':', $line, 2);
            if ($field !== 'data') {
                continue;
            }

            $dataLines[] = ltrim($value, ' ');
        }

        if ($dataLines === []) {
            return null;
        }

        return $this->processLine('data: ' . implode("\n", $dataLines));
    }

    /**
     * Parses a given input line using a custom parser if defined, or returns the line as is.
     *
     * @param string $line The input line to be parsed.
     * @return string|bool Returns the parsed line as a string if successful, or a boolean false on failure.
     */
    protected function parse(string $line): string|bool {
        return match(empty($this->parser)) {
            true => $line,
            false => ($this->parser)($line),
        };
    }
}
